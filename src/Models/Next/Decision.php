<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Decision extends Record
{
    use AppendOnly;

    protected $table = 'appraisal_decisions';

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'decided_at' => 'immutable_datetime',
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

    public function step(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'step_instance_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ActionRequest::class, 'action_request_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function sourceReport(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class, 'source_report_id');
    }

    public function sourceMinutes(): BelongsTo
    {
        return $this->belongsTo(CommissionMinutes::class, 'source_minutes_id');
    }
}
