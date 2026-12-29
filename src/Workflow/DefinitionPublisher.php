<?php

namespace Cheft\Appraisal\Workflow;

use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Models\Next\WorkflowDefinition;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Models\Next\WorkQueue;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Publishes source-controlled runtime contracts, never executable code from settings. */
final class DefinitionPublisher
{
    public function __construct(
        private readonly RuntimeRegistry $registry,
        private readonly WorkflowAuthorizer $authorizer,
    ) {}

    public function publishWorkflow(int $versionId, int $actorId, bool $activate = false): WorkflowVersion
    {
        $this->authorizer->authorize($actorId, 'appraisal.definitions.publish');
        if ($activate) {
            $this->authorizer->authorize($actorId, 'appraisal.definitions.activate');
        }

        return DB::transaction(function () use ($versionId, $actorId, $activate): WorkflowVersion {
            [$definition, $version] = $this->lockWorkflow($versionId);
            $this->authorizer->authorize($actorId, 'appraisal.definitions.publish');
            if ($activate) {
                $this->authorizer->authorize($actorId, 'appraisal.definitions.activate');
            }
            $this->validateWorkflow($definition, $version);
            if ($version->state === 'draft') {
                $version->forceFill(['state' => 'published', 'published_at' => now()])->save();
            }
            if ($activate) {
                $definition->forceFill(['active_version_id' => $version->id])->save();
            }

            return $version;
        });
    }

    public function activateWorkflow(int $versionId, int $actorId): WorkflowVersion
    {
        $this->authorizer->authorize($actorId, 'appraisal.definitions.activate');

        return DB::transaction(function () use ($versionId, $actorId): WorkflowVersion {
            [$definition, $version] = $this->lockWorkflow($versionId);
            $this->authorizer->authorize($actorId, 'appraisal.definitions.activate');
            $this->validateWorkflow($definition, $version);
            if ($version->state !== 'published') {
                self::reject('state', 'Only a published workflow can be activated.');
            }
            // Activation changes a catalogue pointer, never an existing workflow run.
            $definition->forceFill(['active_version_id' => $version->id])->save();

            return $version;
        });
    }

    /** @return array{WorkflowDefinition, WorkflowVersion} */
    private function lockWorkflow(int $versionId): array
    {
        $parentId = WorkflowVersion::query()->findOrFail($versionId)->workflow_id;
        $definition = WorkflowDefinition::query()->lockForUpdate()->findOrFail($parentId);
        $version = WorkflowVersion::query()->lockForUpdate()->findOrFail($versionId);
        if ((int) $version->workflow_id !== (int) $definition->id) {
            self::reject('workflow_id', 'The workflow changed parent; reload it before publishing.');
        }

        return [$definition, $version];
    }

    private function validateWorkflow(WorkflowDefinition $definition, WorkflowVersion $version): void
    {
        Validator::make($definition->attributesToArray(), [
            'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
            'name' => ['required', 'string', 'max:200'],
        ])->validate();
        Validator::make($version->attributesToArray(), [
            'version_no' => ['required', 'integer', 'min:1'],
            'state' => ['required', Rule::in(['draft', 'published'])],
            'runtime_contract' => ['required', 'string', 'max:100'],
            'policy_snapshot' => ['required', 'array'],
            'policy_snapshot.entry_step_code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
            'published_at' => ['nullable', 'date'],
        ])->validate();
        $this->validatePublicationState($version->state, $version->published_at !== null);
        $this->registry->requireRuntime($version->runtime_contract);
        $steps = WorkflowStep::query()->where('workflow_version_id', $version->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $transitions = WorkflowTransition::query()->where('workflow_version_id', $version->id)->orderBy('id')->lockForUpdate()->get();
        if ($steps->isEmpty()) {
            self::reject('steps', 'A published workflow needs at least one step.');
        }
        $codes = [];
        $queues = WorkQueue::query()->whereIn('id', $steps->pluck('default_queue_id')->filter()->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($steps as $step) {
            Validator::make($step->attributesToArray(), [
                'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'phase_code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_.-]*\z/'],
                'kind' => ['required', Rule::in(WorkflowStep::KINDS)],
                'scope' => ['required', Rule::in(WorkflowStep::SCOPES)],
                'handler_key' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'handler_version' => ['required', 'integer', 'min:1'],
                'permission_key' => ['required_if:kind,human', 'nullable', 'string', 'max:150'],
                'policy' => ['nullable', 'array'],
            ])->validate();
            if (in_array($step->code, $codes, true)) {
                self::reject('code', 'Workflow step codes must be distinct within a version.');
            }
            $codes[] = $step->code;
            $this->registry->handler($version->runtime_contract, $step->handler_key, (int) $step->handler_version);
            if ($step->permission_key !== null && ! $this->authorizer->knownAbility($step->permission_key)) {
                self::reject('permission_key', 'Workflow permissions must be explicitly registered.');
            }
            if ($step->default_queue_id !== null) {
                $queue = $queues->get($step->default_queue_id);
                if (! $queue || ! $queue->active || $queue->followup_user_id === null) {
                    self::reject('default_queue_id', 'Default queues must be active and have a follow-up owner.');
                }
            }
        }
        $entry = $steps->firstWhere('code', $version->policy_snapshot['entry_step_code']);
        if (! $entry) {
            self::reject('policy_snapshot.entry_step_code', 'The entry step must belong to this workflow version.');
        }
        $side = $steps->filter(fn (WorkflowStep $step): bool => ($step->policy['is_primary'] ?? true) === false);
        foreach ($steps->diffKeys($side) as $primary) {
            if (! in_array($primary->scope, ['main_service', 'information', 'delivery_coordination'], true)) {
                self::reject('scope', 'Independent domain scopes cannot route the primary execution.');
            }
        }
        if ($side->isNotEmpty()) {
            $expected = match ($version->runtime_contract) {
                ContractRuntime::CONTRACT => ContractRuntime::SIDES,
                OperationsRuntime::CONTRACT, 'ravi.review.v1' => OperationsRuntime::SIDES,
                'ravi.intake.v1' => [
                    'info.awaiting_customer' => ['information', 'ravi.information', null],
                    'info.response_review' => ['information', 'ravi.information', 'appraisal.cases.information.review'],
                ],
                default => [],
            };
            $actualCodes = $side->pluck('code')->sort()->values()->all();
            $expectedCodes = array_keys($expected);
            sort($expectedCodes);
            if ($actualCodes !== $expectedCodes || $expected === []) {
                self::reject('steps', 'Only the exact registered domain side definitions may be non-primary.');
            }
            foreach ($side as $step) {
                [$scope, $handler, $permission] = $expected[$step->code];
                if ($step->scope !== $scope || $step->handler_key !== $handler || $step->permission_key !== $permission || (int) $step->handler_version !== 1
                    || $transitions->contains(fn ($transition): bool => (int) $transition->from_step_id === (int) $step->id || (int) $transition->to_step_id === (int) $step->id)) {
                    self::reject('steps', 'Independent side work is managed only by its domain service.');
                }
            }
            if ($side->has($entry->id)) {
                self::reject('steps', 'The entry step must be primary.');
            }
        }
        $this->validateTransitions($version, $steps->diffKeys($side), $transitions, (int) $entry->id);
    }

    private function validateTransitions(WorkflowVersion $version, Collection $steps, Collection $transitions, int $entryId): void
    {
        $edges = [];
        $reverse = [];
        $terminalSteps = [];
        $groups = [];
        foreach ($transitions as $transition) {
            Validator::make($transition->attributesToArray(), [
                'action_key' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'target_kind' => ['required', Rule::in(['step', 'end'])],
                'guard_key' => ['nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'effect_key' => ['nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/'],
                'priority' => ['required', 'integer', 'min:0'],
            ])->validate();
            if (! $steps->has($transition->from_step_id)) {
                self::reject('from_step_id', 'Transition sources must belong to the same workflow version.');
            }
            if ($transition->target_kind === 'step') {
                if ($transition->to_step_id === null || ! $steps->has($transition->to_step_id)) {
                    self::reject('to_step_id', 'Transition destinations must belong to the same workflow version.');
                }
                $edges[(int) $transition->from_step_id][] = (int) $transition->to_step_id;
                $reverse[(int) $transition->to_step_id][] = (int) $transition->from_step_id;
            } elseif ($transition->to_step_id !== null || ! filled($transition->guard_key) || ! filled($transition->effect_key)) {
                self::reject('target_kind', 'End transitions require an explicit registered guard and effect, with no destination.');
            } else {
                if ($steps->get($transition->from_step_id)->scope !== 'main_service') {
                    self::reject('scope', 'Only a main-service step may close the main execution.');
                }
                $terminalSteps[] = (int) $transition->from_step_id;
            }
            if ($transition->guard_key !== null) {
                $this->registry->guard($version->runtime_contract, $transition->guard_key);
            }
            if ($transition->effect_key !== null) {
                $this->registry->effect($version->runtime_contract, $transition->effect_key);
            }
            $groups[$transition->from_step_id.':'.$transition->action_key][] = $transition;
        }
        foreach ($groups as $group) {
            $ordered = collect($group)->sortBy('priority')->values();
            $priorities = [];
            foreach ($ordered as $index => $transition) {
                if (in_array((int) $transition->priority, $priorities, true)) {
                    self::reject('priority', 'Transition priorities must be distinct for each source and action.');
                }
                $priorities[] = (int) $transition->priority;
                if ($transition->guard_key === null && $index !== $ordered->count() - 1) {
                    self::reject('guard_key', 'An unguarded fallback must be the last transition for its source and action.');
                }
            }
        }
        $reachable = $this->walk([$entryId], $edges);
        if (count($reachable) !== $steps->count()) {
            self::reject('steps', 'Every step must be reachable from the entry step.');
        }
        if ($terminalSteps === [] || count($this->walk($terminalSteps, $reverse)) !== $steps->count()) {
            self::reject('transitions', 'Every step must have a potential route to an explicit end transition.');
        }
    }

    /** @return array<int, true> */
    private function walk(array $pending, array $edges): array
    {
        $seen = [];
        while ($pending !== []) {
            $id = (int) array_pop($pending);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($edges[$id] ?? [] as $target) {
                $pending[] = $target;
            }
        }

        return $seen;
    }

    private function validatePublicationState(string $state, bool $hasTimestamp): void
    {
        if (($state === 'published') !== $hasTimestamp) {
            self::reject('published_at', 'Publication state and timestamp must agree.');
        }
    }

    private static function reject(string $attribute, string $message): never
    {
        throw ValidationException::withMessages([$attribute => $message]);
    }
}
