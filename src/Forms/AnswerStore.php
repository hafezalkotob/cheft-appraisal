<?php

namespace Cheft\Appraisal\Forms;

use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\FormAnswer;
use Cheft\Appraisal\Models\Next\ReportVersion;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Values and their units are response data; edits to the bank never rewrite them. */
final class AnswerStore
{
    public function save(ApplicantSubmission|ReportVersion $owner, array $schema, array $values): void
    {
        DB::transaction(function () use ($owner, $schema, $values): void {
            $stored = $owner->newQuery()->lockForUpdate()->findOrFail($owner->id);
            if ($stored->state !== 'draft' || $stored->getRawOriginal('prepared_at') !== null || $stored->getRawOriginal('signed_at') !== null) {
                throw new DomainException('Finalized form answers cannot be changed.');
            }
            if ((int) ($schema['form_id'] ?? 0) !== (int) $stored->form_id) {
                throw new DomainException('The response form does not match its owner.');
            }
            $existing = $stored->responseFields()->get();
            // Once an answer has been created, its field meaning remains its own.
            if ($existing->isNotEmpty() && ! hash_equals(FormSchema::token($this->schema($stored)), FormSchema::token($schema))) {
                throw new DomainException('Recorded response fields cannot be silently redefined.');
            }
            $clean = app(FormSchema::class)->answers($schema, $values, false);
            $column = $stored instanceof ApplicantSubmission ? 'applicant_submission_id' : 'report_version_id';
            foreach ($schema['fields'] ?? [] as $field) {
                $answer = $existing->firstWhere('field_id', (int) $field['field_id']);
                if (! $answer) {
                    $answer = new FormAnswer([
                        $column => $stored->id, 'field_id' => $field['field_id'], 'input_key' => $field['input_key'],
                        'label' => $field['label'], 'type' => $field['type'], 'unit' => $field['unit'] ?? null,
                        'description' => $field['description'] ?? null, 'options' => $field['options'] ?? [],
                        'validation' => $field['validation'] ?? [], 'required' => (bool) ($field['required'] ?? false),
                        'position' => $field['position'] ?? 0, 'presentation' => $field['presentation'] ?? [],
                    ]);
                }
                $answer->value = $clean[$field['input_key']] ?? null;
                $answer->save();
            }
            $owner->unsetRelation('responseFields');
        });
    }

    public function values(ApplicantSubmission|ReportVersion $owner): array
    {
        if (! $owner->exists) {
            return [];
        }

        return $owner->responseFields()->get()->filter(fn (FormAnswer $answer) => $answer->value !== null)
            ->mapWithKeys(fn (FormAnswer $answer) => [$answer->input_key => $answer->value])->all();
    }

    public function schema(ApplicantSubmission|ReportVersion $owner): array
    {
        return ['form_id' => (int) $owner->form_id, 'scope' => $owner instanceof ApplicantSubmission ? 'applicant' : 'expert',
            'fields' => $owner->exists ? $owner->responseFields()->get()->map(fn (FormAnswer $answer) => [
                'field_id' => (int) $answer->field_id, 'input_key' => $answer->input_key,
                'label' => $answer->label, 'type' => $answer->type, 'unit' => $answer->unit,
                'description' => $answer->description, 'options' => $answer->options ?? [], 'validation' => $answer->validation ?? [],
                'required' => (bool) $answer->required, 'position' => (int) $answer->position, 'presentation' => $answer->presentation ?? [],
            ])->all() : []];
    }
}
