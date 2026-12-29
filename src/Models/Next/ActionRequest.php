<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ActionRequest extends Record
{
    protected $table = 'appraisal_action_requests';

    protected function casts(): array
    {
        return [
            'resolved_at' => 'immutable_datetime',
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

    public function origin(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'origin_instance_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function resolution(): BelongsTo
    {
        return $this->belongsTo(Decision::class, 'resolved_decision_id');
    }
}
