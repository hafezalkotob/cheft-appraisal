<?php

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Hold extends Record
{
    protected $table = 'appraisal_holds';

    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'target_instance_id');
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'origin_instance_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ActionRequest::class, 'source_request_id');
    }
}
