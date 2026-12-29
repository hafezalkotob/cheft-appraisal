<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Cheft\Appraisal\Models\Next\Concerns\HasFormAnswers;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ApplicantSubmission extends Record
{
    use FrozenDocument {
        documentIsFrozen as private stateIsFrozen;
    }
    use HasFormAnswers;

    protected $table = 'appraisal_applicant_submissions';

    protected $attributes = ['state' => 'draft'];

    protected function casts(): array
    {
        return [
            'declared_price_known' => 'boolean',
            'declared_value_rial' => 'integer',
            'version_no' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'prepared_at' => 'immutable_datetime',
        ];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class, 'form_id')->withTrashed();
    }

    protected function immutableStates(): array
    {
        return ['prepared', 'submitted'];
    }

    protected function mutableAfterFreeze(): array
    {
        return ['state', 'submitted_at', 'updated_at'];
    }

    protected function documentIsFrozen(): bool
    {
        return $this->getRawOriginal('prepared_at') !== null || $this->stateIsFrozen();
    }

    protected function validateRecord(): void
    {
        $this->requireValue('state', ['draft', 'prepared', 'submitted']);
        if ($this->state !== 'draft' && ! $this->prepared_at) {
            throw new \InvalidArgumentException('Prepared submissions require their preparation timestamp.');
        }
        if ($this->exists && $this->getRawOriginal('prepared_at') && $this->state === 'draft') {
            throw new \InvalidArgumentException('A prepared submission cannot return to a mutable draft.');
        }
    }
}
