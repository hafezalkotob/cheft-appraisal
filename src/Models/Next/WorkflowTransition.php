<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDefinition;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class WorkflowTransition extends Record
{
    use FrozenDefinition;

    public const TARGET_KINDS = ['step', 'resume_origin', 'end'];

    protected $table = 'appraisal_workflow_transitions';

    protected $attributes = ['target_kind' => 'step', 'priority' => 0];

    protected function casts(): array
    {
        return ['priority' => 'integer'];
    }

    protected function definitionIsFrozen(): bool
    {
        $ids = array_filter([$this->workflow_version_id, $this->getRawOriginal('workflow_version_id')]);

        return WorkflowVersion::query()->whereIn('id', $ids)->where(fn ($query) => $query->where('state', 'published')->orWhereNotNull('published_at'))->exists();
    }

    protected static function booted(): void
    {
        self::saving(function (self $transition): void {
            Validator::make($transition->attributesToArray(), [
                'action_key' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'target_kind' => ['required', Rule::in(self::TARGET_KINDS)],
                'guard_key' => ['nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'effect_key' => ['nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'priority' => ['required', 'integer', 'min:0'],
            ])->validate();
            if (($transition->target_kind === 'step') !== ($transition->to_step_id !== null)) {
                throw ValidationException::withMessages(['to_step_id' => 'Only a fixed step target must specify a destination step.']);
            }
            foreach (['from_step_id', 'to_step_id'] as $column) {
                if ($transition->{$column} === null) {
                    continue;
                }
                $step = WorkflowStep::query()->find($transition->{$column});
                if (! $step || (int) $step->workflow_version_id !== (int) $transition->workflow_version_id) {
                    throw ValidationException::withMessages([$column => 'Transition steps must belong to the same workflow version.']);
                }
            }
        });
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'workflow_version_id');
    }

    public function fromStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'from_step_id');
    }

    public function toStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'to_step_id');
    }
}
