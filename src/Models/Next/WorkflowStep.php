<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDefinition;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class WorkflowStep extends Record
{
    use FrozenDefinition;

    public const KINDS = ['human', 'wait', 'automatic', 'status'];

    public const SCOPES = ['main_service', 'information', 'delivery_coordination', 'hold_resolution', 'custody_actual', 'financial_reconciliation', 'official_followup'];

    protected $table = 'appraisal_workflow_steps';

    protected $attributes = ['handler_version' => 1];

    protected function casts(): array
    {
        return ['handler_version' => 'integer', 'policy' => 'array'];
    }

    protected function definitionIsFrozen(): bool
    {
        $ids = array_filter([$this->workflow_version_id, $this->getRawOriginal('workflow_version_id')]);

        return WorkflowVersion::query()->whereIn('id', $ids)->where(fn ($query) => $query->where('state', 'published')->orWhereNotNull('published_at'))->exists();
    }

    protected static function booted(): void
    {
        self::saving(function (self $step): void {
            Validator::make($step->attributesToArray(), [
                'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'phase_code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'kind' => ['required', Rule::in(self::KINDS)],
                'scope' => ['required', Rule::in(self::SCOPES)],
                'handler_key' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'handler_version' => ['required', 'integer', 'min:1'],
                'permission_key' => ['nullable', 'string', 'max:150', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'policy' => ['nullable', 'array'],
            ])->validate();
        });
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'workflow_version_id');
    }

    public function defaultQueue(): BelongsTo
    {
        return $this->belongsTo(WorkQueue::class, 'default_queue_id');
    }

    public function outgoingTransitions(): HasMany
    {
        return $this->hasMany(WorkflowTransition::class, 'from_step_id');
    }

    public function incomingTransitions(): HasMany
    {
        return $this->hasMany(WorkflowTransition::class, 'to_step_id');
    }

    public function instances(): HasMany
    {
        return $this->hasMany(StepInstance::class, 'step_definition_id');
    }
}
