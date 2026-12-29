<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Cheft\Appraisal\Models\Next\Concerns\HasFormAnswers;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class ReportVersion extends Record
{
    use FrozenDocument;
    use HasFormAnswers;

    protected $table = 'appraisal_report_versions';

    protected $attributes = ['state' => 'draft'];

    protected $hidden = ['content_digest'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'valuation_rial' => 'integer', 'signed_at' => 'immutable_datetime'];
    }

    protected function immutableStates(): array
    {
        return ['signed'];
    }

    protected function documentIsFrozen(): bool
    {
        return $this->getRawOriginal('signed_at') !== null
            || in_array($this->getRawOriginal('state'), $this->immutableStates(), true);
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(ReviewMission::class, 'mission_id');
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class, 'form_id')->withTrashed();
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }

    public function signature(): HasOne
    {
        return $this->hasOne(Signature::class, 'report_id');
    }
}
