<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Forms\AnswerStore;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\FormAnswer;
use Cheft\Appraisal\Models\Next\FormField;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class FormAnswersTest extends IsolatedDatabaseTestCase
{
    private function fixture(): array
    {
        $field = Field::create(['code' => 'length', 'label' => 'Length', 'type' => 'number', 'unit' => 'cm', 'description' => 'Measure the original object']);
        $form = Form::create(['code' => 'measurements', 'title' => 'Measurements', 'scope' => 'applicant']);
        FormField::create(['form_id' => $form->id, 'field_id' => $field->id, 'required' => true, 'position' => 0]);
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'ANSWERS']);
        $submission = ApplicantSubmission::create(['case_id' => $case, 'form_id' => $form->id, 'version_no' => 1, 'title' => 'Artwork', 'declared_price_known' => true, 'declared_value_rial' => 1000]);

        return [$field, $form, $submission];
    }

    public function test_each_response_owns_its_value_unit_and_field_definition_without_form_versions(): void
    {
        [$field, $form, $old] = $this->fixture();
        $store = new AnswerStore;
        $store->save($old, FormSchema::forForm($form), ['length' => 100]);
        $field->fill(['unit' => 'mm', 'type' => 'text', 'label' => 'Length in mm'])->save();
        $new = ApplicantSubmission::create(['case_id' => $old->case_id, 'form_id' => $form->id, 'version_no' => 2, 'title' => 'Another submission', 'declared_price_known' => true, 'declared_value_rial' => 1000]);
        $store->save($new, FormSchema::forForm($form), ['length' => '1000']);
        self::assertSame(['length' => 100], $old->fresh()->answers);
        self::assertSame(['length' => '1000'], $new->fresh()->answers);
        self::assertSame('cm', $old->answer_schema['fields'][0]['unit']);
        self::assertSame('number', $old->answer_schema['fields'][0]['type']);
        self::assertSame('mm', $new->answer_schema['fields'][0]['unit']);
        self::assertSame('text', $new->answer_schema['fields'][0]['type']);
        self::assertSame(2, FormAnswer::count());
        self::assertSame(1, Field::count());
        self::assertSame(1, Form::count());
    }

    public function test_removing_form_row_and_bank_field_does_not_remove_response_data(): void
    {
        [$field, $form, $submission] = $this->fixture();
        (new AnswerStore)->save($submission, FormSchema::forForm($form), ['length' => 100]);
        $form->fields()->delete();
        $field->delete();
        self::assertSame([], FormSchema::forForm($form)['fields']);
        self::assertSame(['length' => 100], $submission->fresh()->answers);
        self::assertSame('Length', $submission->answer_schema['fields'][0]['label']);
        self::assertSame('cm', $submission->answer_schema['fields'][0]['unit']);
        self::assertSame('Measure the original object', $submission->answer_schema['fields'][0]['description']);
    }

    public function test_current_bank_metadata_cannot_silently_replace_existing_response_units(): void
    {
        [$field, $form, $submission] = $this->fixture();
        $store = new AnswerStore;
        $store->save($submission, FormSchema::forForm($form), ['length' => 100]);
        $field->fill(['unit' => 'mm'])->save();
        try {
            $store->save($submission, FormSchema::forForm($form), ['length' => 1000]);
            self::fail('Existing response metadata must remain its own.');
        } catch (DomainException) {
            self::assertSame(['length' => 100], $submission->fresh()->answers);
            self::assertSame('cm', $submission->answer_schema['fields'][0]['unit']);
        }
    }

    public function test_prepared_submission_answer_cannot_be_modified_or_deleted(): void
    {
        [, $form, $submission] = $this->fixture();
        $store = new AnswerStore;
        $schema = FormSchema::forForm($form);
        $store->save($submission, $schema, ['length' => 100]);
        $stale = FormAnswer::firstOrFail();
        DB::table('appraisal_applicant_submissions')->where('id', $submission->id)->update(['state' => 'prepared', 'prepared_at' => self::TIME]);
        foreach (['save', 'delete', 'store'] as $operation) {
            try {
                if ($operation === 'store') {
                    $store->save($submission, $schema, ['length' => 999]);
                } elseif ($operation === 'save') {
                    $stale->value = 999;
                    $stale->save();
                } else {
                    $stale->delete();
                }
                self::fail('Prepared answers cannot be changed through '.$operation);
            } catch (DomainException) {
                self::assertSame(['length' => 100], $submission->fresh()->answers);
            }
        }
    }

    public function test_answer_requires_exactly_one_concrete_owner_at_database_boundary(): void
    {
        [$field] = $this->fixture();
        $this->expectException(QueryException::class);
        $this->insert('appraisal_form_answers', ['field_id' => $field->id, 'input_key' => 'length', 'label' => 'Length', 'type' => 'number']);
    }
}
