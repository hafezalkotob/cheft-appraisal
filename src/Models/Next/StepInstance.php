<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StepInstance extends Record
{
    protected $table = 'appraisal_step_instances';

    protected $attributes = ['state' => 'ready'];

    protected function validateRecord(): void
    {
        $this->requireValue('state', ['ready', 'waiting', 'in_progress', 'suspended', 'completed', 'cancelled']);
        $definition = WorkflowStep::findOrFail($this->step_definition_id);
        $run = WorkflowRun::findOrFail($this->run_id);
        if ((int) $definition->workflow_version_id !== (int) $this->workflow_version_id
            || ((! $this->exists || $this->isDirty(['run_id', 'workflow_version_id', 'step_definition_id'])) && (int) $run->workflow_version_id !== (int) $this->workflow_version_id)) {
            throw new \InvalidArgumentException('The step definition and execution must use the recorded workflow version.');
        }
        foreach (['origin_instance_id', 'parent_instance_id'] as $column) {
            if ($this->$column && (int) self::findOrFail($this->$column)->run_id !== (int) $this->run_id) {
                throw new \InvalidArgumentException('Related step executions must belong to the same run.');
            }
        }
        if ($this->mission_id && (int) ReviewMission::findOrFail($this->mission_id)->run_id !== (int) $this->run_id) {
            throw new \InvalidArgumentException('The mission belongs to another execution.');
        }
    }

    protected function casts(): array
    {
        return [
            'entered_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'result' => 'array',
            'lock_version' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'step_definition_id');
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'origin_instance_id');
    }

    public function parentInstance(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'parent_instance_id');
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(ReviewMission::class, 'mission_id');
    }

    public function queue(): BelongsTo
    {
        return $this->belongsTo(WorkQueue::class, 'queue_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function followupUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'followup_user_id');
    }

    public function holds(): HasMany
    {
        return $this->hasMany(Hold::class, 'target_instance_id');
    }
}
