<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ReviewMission extends Record
{
    protected $table = 'appraisal_review_missions';

    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'sequence_no' => 'integer',
        ];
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

    public function expert(): BelongsTo
    {
        return $this->belongsTo(User::class, 'expert_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function sourceMission(): BelongsTo
    {
        return $this->belongsTo(ReviewMission::class, 'source_mission_id');
    }

    public function sourceDecision(): BelongsTo
    {
        return $this->belongsTo(Decision::class, 'source_decision_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ReportVersion::class, 'mission_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(StepInstance::class, 'mission_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'mission_id');
    }
}
