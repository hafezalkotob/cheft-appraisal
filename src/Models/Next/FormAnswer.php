<?php

namespace Cheft\Appraisal\Models\Next;

use DomainException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FormAnswer extends Record
{
    protected $table = 'appraisal_form_answers';

    protected function casts(): array
    {
        return ['value' => 'json', 'options' => 'array', 'validation' => 'array', 'presentation' => 'array', 'required' => 'boolean', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        self::saving(fn (self $answer) => $answer->assertEditable());
        self::deleting(fn (self $answer) => $answer->assertEditable());
    }

    private function assertEditable(): void
    {
        if (($this->applicant_submission_id !== null) === ($this->report_version_id !== null)) {
            throw new DomainException('A form answer must belong to exactly one submission or report.');
        }
        if ($this->exists && $this->isDirty(['applicant_submission_id', 'report_version_id', 'field_id', 'input_key'])) {
            throw new DomainException('A form answer cannot change its owner or field.');
        }
        $owner = $this->applicant_submission_id !== null
            ? ApplicantSubmission::findOrFail($this->applicant_submission_id)
            : ReportVersion::findOrFail($this->report_version_id);
        if ($owner->state !== 'draft' || $owner->getRawOriginal('prepared_at') !== null || $owner->getRawOriginal('signed_at') !== null) {
            throw new DomainException('Finalized form answers cannot be modified.');
        }
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class)->withTrashed();
    }
}
