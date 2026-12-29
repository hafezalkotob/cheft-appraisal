<?php

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class WorkflowRun extends Record
{
    protected $table = 'appraisal_workflow_runs';

    protected $attributes = ['kind' => 'main', 'lifecycle' => 'draft', 'lock_version' => 0];

    protected function validateRecord(): void
    {
        $this->requireValue('kind', ['main', 'followup']);
        $this->requireValue('lifecycle', ['draft', 'active', 'paused', 'closed']);
        if ((! $this->exists || $this->isDirty('workflow_version_id')) && WorkflowVersion::findOrFail($this->workflow_version_id)->state !== 'published') {
            throw new \InvalidArgumentException('Executions require a published workflow version.');
        }
        if ($this->primary_step_instance_id && (int) StepInstance::findOrFail($this->primary_step_instance_id)->run_id !== (int) $this->id) {
            throw new \InvalidArgumentException('The primary step must belong to this execution.');
        }
    }

    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'lock_version' => 'integer',
        ];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'workflow_version_id');
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'service_request_id');
    }

    public function primaryStep(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'primary_step_instance_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(StepInstance::class, 'run_id');
    }

    public function holds(): HasMany
    {
        return $this->hasMany(Hold::class, 'run_id');
    }
}
