<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class InformationRequest extends Record
{
    protected $table = 'appraisal_information_requests';

    protected function casts(): array
    {
        return [
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'origin_instance_id');
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(ReviewMission::class, 'mission_id');
    }

    public function hold(): BelongsTo
    {
        return $this->belongsTo(Hold::class, 'hold_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }
}
