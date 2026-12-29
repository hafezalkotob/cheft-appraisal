<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CaseEvent extends Record
{
    use AppendOnly;

    protected $table = 'appraisal_case_events';

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'immutable_datetime',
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

    public function step(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'step_instance_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
