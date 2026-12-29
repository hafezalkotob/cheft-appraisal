<?php

namespace Cheft\Appraisal\Models\Next\Concerns;

use Cheft\Appraisal\Forms\AnswerStore;
use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\FormAnswer;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasFormAnswers
{
    public function responseFields(): HasMany
    {
        return $this->hasMany(FormAnswer::class, $this instanceof ApplicantSubmission ? 'applicant_submission_id' : 'report_version_id')
            ->orderBy('position')->orderBy('id');
    }

    public function getAnswersAttribute(): array
    {
        return app(AnswerStore::class)->values($this);
    }

    public function getAnswerSchemaAttribute(): array
    {
        return app(AnswerStore::class)->schema($this);
    }
}
