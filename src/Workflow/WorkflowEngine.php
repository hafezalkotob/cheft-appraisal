<?php

namespace Cheft\Appraisal\Workflow;

use Cheft\Appraisal\Models\Next\CaseEvent;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\NotificationIntent;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowDefinition;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Models\Next\WorkQueue;
use DateTimeImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use JsonException;

/** Database-only execution. Registered handlers must not perform external I/O. */
final class WorkflowEngine
{
    private const OPEN_STATES = ['ready', 'waiting', 'in_progress', 'suspended'];

    private const INDEPENDENT_SCOPES = ['custody_actual', 'financial_reconciliation', 'official_followup'];

    private const CLOSURE_REASONS = ['rejected', 'withdrawn', 'appraised_only', 'contract_completed'];

    public function __construct(
        private readonly RuntimeRegistry $registry,
        private readonly WorkflowAuthorizer $authorizer,
    ) {}

    public function startMain(int $caseId, string $workflowCode, int $actorId, int $expectedCaseVersion, string $operationKey, array $assignment = [], ?int $workflowVersionId = null, bool $asApplicant = false): WorkflowRun
    {
        $this->key($operationKey);
        $this->token($workflowCode, 'workflow_code', 100);
        $assignment = $this->assignmentPayload($assignment);
        $fingerprint = $this->fingerprint(['operation' => 'start_main', 'case_id' => $caseId, 'workflow_code' => $workflowCode, 'actor_id' => $actorId, 'assignment' => $assignment, ...($workflowVersionId === null ? [] : ['workflow_version_id' => $workflowVersionId]), ...($asApplicant ? ['as_applicant' => true] : [])]);

        return DB::transaction(function () use ($caseId, $workflowCode, $actorId, $expectedCaseVersion, $operationKey, $assignment, $workflowVersionId, $asApplicant, $fingerprint): WorkflowRun {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            if ($asApplicant) {
                $this->applicantCommand($case, $actorId, $workflowVersionId, 'start');
            } else {
                $this->authorize($actorId, 'appraisal.workflow.start', $case);
            }
            if ($event = $this->replay($case, $operationKey, $fingerprint)) {
                return $this->replayedRun($case, $event);
            }
            $this->expectVersion($case->lock_version, $expectedCaseVersion, 'case');
            $creationKey = 'main:case:'.$case->id;
            if ($case->main_run_id !== null || WorkflowRun::query()->where('creation_key', $creationKey)->orWhere(fn ($query) => $query->where('case_id', $case->id)->where('kind', 'main'))->exists()) {
                throw new DomainException('The main workflow already exists; only the original operation can be replayed.');
            }

            $workflow = WorkflowDefinition::query()->where('code', $workflowCode)->lockForUpdate()->firstOrFail();
            $version = WorkflowVersion::query()->lockForUpdate()->findOrFail($workflowVersionId ?? $workflow->active_version_id);
            if ((int) $version->workflow_id !== (int) $workflow->id || $version->state !== 'published' || $version->published_at === null) {
                throw new DomainException('An active published version of this workflow is required.');
            }
            $this->registry->requireRuntime($version->runtime_contract);
            $entryCode = $version->policy_snapshot['entry_step_code'] ?? null;
            if (! is_string($entryCode) || $entryCode === '') {
                throw new DomainException('The published workflow has no explicit entry step.');
            }
            $definition = WorkflowStep::query()->where('workflow_version_id', $version->id)->where('code', $entryCode)->firstOrFail();
            $this->mainScope($definition);
            $handler = $this->registry->handler($version->runtime_contract, $definition->handler_key, (int) $definition->handler_version);
            $resolvedAssignment = $this->resolveAssignment($definition, $assignment);

            $run = WorkflowRun::create([
                'case_id' => $case->id, 'workflow_version_id' => $version->id,
                'kind' => 'main', 'lifecycle' => 'active', 'creation_key' => $creationKey,
                'opened_at' => now(), 'lock_version' => 0,
            ]);
            $step = $this->createStep($run, $definition, $resolvedAssignment, $operationKey);
            $run->primary_step_instance_id = $step->id;
            $run->save();
            $case->main_run_id = $run->id;
            $this->bumpCase($case);
            $handler->enter(new ExecutionContext($case, $run, $step, $actorId));
            $this->record($case, $run, $step, $actorId, 'workflow.started', $operationKey, $fingerprint, ['run_id' => $run->id, 'step_instance_id' => $step->id], ['workflow_version_id' => $version->id]);

            return $run->refresh();
        }, 3);
    }

    public function transition(int $instanceId, string $action, array $input, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $operationKey, array $assignment = [], bool $asApplicant = false): WorkflowRun
    {
        $this->key($operationKey);
        $this->token($action, 'action', 100);
        $assignment = $this->assignmentPayload($assignment);
        $fingerprint = $this->fingerprint(['operation' => 'transition', 'instance_id' => $instanceId, 'action' => $action, 'input' => $input, 'actor_id' => $actorId, 'assignment' => $assignment, ...($asApplicant ? ['as_applicant' => true] : [])]);

        return DB::transaction(function () use ($instanceId, $action, $input, $actorId, $expectedRunVersion, $expectedStepVersion, $operationKey, $assignment, $asApplicant, $fingerprint): WorkflowRun {
            [$case, $run, $step] = $this->lockStep($instanceId);
            $definition = WorkflowStep::query()->findOrFail($step->step_definition_id);
            if ($asApplicant) {
                $this->applicantCommand($case, $actorId, (int) $run->workflow_version_id, $action);
                if (! in_array($action, $definition->policy['applicant_actions'] ?? [], true)) {
                    throw new DomainException('This step does not allow this applicant action.');
                }
            } else {
                $this->authorize($actorId, 'appraisal.workflow.advance', $case, $step);
            }
            if (! $asApplicant && $definition->permission_key !== null && $definition->permission_key !== '') {
                $this->authorize($actorId, $definition->permission_key, $case, $step);
            }
            if (! $asApplicant && $definition->kind === 'human' && $step->assigned_to !== null && (int) $step->assigned_to !== $actorId) {
                $this->authorize($actorId, 'appraisal.workflow.override_assignment', $case, $step);
            }
            if ($event = $this->replay($case, $operationKey, $fingerprint)) {
                return $this->replayedRun($case, $event, $run->id);
            }
            $this->expectVersion($run->lock_version, $expectedRunVersion, 'run');
            $this->expectVersion($step->lock_version, $expectedStepVersion, 'step');
            $this->requirePrimary($run, $step, $definition);
            if ($run->lifecycle !== 'active') {
                throw new DomainException('The main workflow must be active to advance.');
            }
            if (! in_array($step->state, ['ready', 'waiting', 'in_progress'], true)) {
                throw new DomainException('This step cannot advance from its current state.');
            }
            if (! ($asApplicant && $action === 'withdraw') && Hold::query()->where('run_id', $run->id)->whereNull('released_at')->where(fn ($query) => $query->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists()) {
                throw new DomainException('An active hold blocks this work.');
            }
            $version = $this->runtimeVersion($run, $step, $definition);
            $context = new ExecutionContext($case, $run, $step, $actorId);
            $this->registry->handler($version->runtime_contract, $definition->handler_key, (int) $definition->handler_version)->validate($context, $action, $input);
            $transition = $this->selectTransition($version, $definition, $context, $action, $input);

            $nextDefinition = null;
            $nextHandler = null;
            $resolvedAssignment = [];
            if ($transition->target_kind === 'step') {
                $nextDefinition = WorkflowStep::query()->findOrFail($transition->to_step_id);
                if ((int) $nextDefinition->workflow_version_id !== (int) $version->id) {
                    throw new DomainException('The destination must belong to the same workflow version.');
                }
                $this->mainScope($nextDefinition);
                $nextHandler = $this->registry->handler($version->runtime_contract, $nextDefinition->handler_key, (int) $nextDefinition->handler_version);
                $resolvedAssignment = $this->resolveAssignment($nextDefinition, $assignment);
            } else {
                if ($definition->scope !== 'main_service') {
                    throw new DomainException('Only a main-service step may close the main execution.');
                }
                if (! in_array($input['closure_reason'] ?? null, self::CLOSURE_REASONS, true)) {
                    throw ValidationException::withMessages(['closure_reason' => 'An explicit supported closure reason is required.']);
                }
            }

            if ($transition->effect_key !== null && $transition->effect_key !== '') {
                ($this->registry->effect($version->runtime_contract, $transition->effect_key))($context, $action, $input);
            }
            $step->state = 'completed';
            $step->ended_at = now();
            $step->result = ['action' => $action, 'transition_id' => $transition->id];
            $step->lock_version = (int) $step->lock_version + 1;
            $step->save();

            $next = null;
            if ($nextDefinition !== null) {
                $next = $this->createStep($run, $nextDefinition, $resolvedAssignment, $operationKey, $step);
                $run->primary_step_instance_id = $next->id;
            } else {
                $this->closeWork($run, $step);
                $run->primary_step_instance_id = null;
                $run->lifecycle = 'closed';
                $run->closure_reason = $input['closure_reason'];
                $run->closed_at = now();
            }
            $run->lock_version = (int) $run->lock_version + 1;
            $run->save();
            $this->bumpCase($case);
            if ($next !== null) {
                $nextHandler->enter(new ExecutionContext($case, $run, $next, $actorId));
            }
            $this->record($case, $run, $step, $actorId, 'workflow.transitioned', $operationKey, $fingerprint,
                ['run_id' => $run->id, 'step_instance_id' => $step->id, 'next_step_instance_id' => $next?->id],
                ['action' => $action, 'transition_id' => $transition->id, 'target_kind' => $transition->target_kind]);

            return $run->refresh();
        }, 3);
    }

    public function openHold(int $runId, int $actorId, int $expectedRunVersion, string $operationKey, string $kind, string $scope, string $reason, ?int $targetInstanceId = null): Hold
    {
        $this->key($operationKey);
        $this->token($kind, 'kind', 40);
        $reason = $this->reason($reason);
        if (! in_array($scope, WorkflowStep::SCOPES, true) || $scope === 'hold_resolution') {
            throw ValidationException::withMessages(['scope' => 'This hold scope is not supported.']);
        }
        if (($scope === 'main_service') !== ($targetInstanceId === null)) {
            throw ValidationException::withMessages(['target_instance_id' => 'Main-service holds are global; other holds require a specific target.']);
        }
        $fingerprint = $this->fingerprint(['operation' => 'open_hold', 'run_id' => $runId, 'actor_id' => $actorId, 'kind' => $kind, 'scope' => $scope, 'reason' => $reason, 'target_instance_id' => $targetInstanceId]);

        return DB::transaction(function () use ($runId, $actorId, $expectedRunVersion, $operationKey, $kind, $scope, $reason, $targetInstanceId, $fingerprint): Hold {
            [$case, $run] = $this->lockRun($runId);
            // Never lock another case's work while holding this case lock.
            $target = $targetInstanceId === null ? null : StepInstance::query()->where('run_id', $run->id)->lockForUpdate()->find($targetInstanceId);
            if ($targetInstanceId !== null && $target === null) {
                throw new DomainException('The hold target must belong to this execution.');
            }
            $this->authorize($actorId, 'appraisal.workflow.hold', $case, $target);
            if ($event = $this->replay($case, $operationKey, $fingerprint)) {
                return $this->replayedHold($run, $event);
            }
            $this->expectVersion($run->lock_version, $expectedRunVersion, 'run');
            if (! in_array($run->lifecycle, ['active', 'paused'], true)) {
                throw new DomainException('New holds require an active or paused execution.');
            }
            if ($target !== null && ((int) $target->run_id !== (int) $run->id || $target->definition->scope !== $scope || ! in_array($target->state, self::OPEN_STATES, true))) {
                throw new DomainException('The hold target must be open work in this execution and scope.');
            }
            $hold = Hold::create([
                'run_id' => $run->id, 'target_instance_id' => $target?->id,
                'created_by' => $actorId, 'kind' => $kind, 'scope' => $scope,
                'reason' => $reason, 'opened_at' => now(),
            ]);
            $this->bumpRunAndCase($run, $case);
            $this->record($case, $run, $target, $actorId, 'workflow.hold_opened', $operationKey, $fingerprint, ['run_id' => $run->id, 'hold_id' => $hold->id], ['kind' => $kind, 'scope' => $scope]);

            return $hold;
        }, 3);
    }

    public function releaseHold(int $holdId, int $actorId, int $expectedRunVersion, string $operationKey): Hold
    {
        $this->key($operationKey);
        $fingerprint = $this->fingerprint(['operation' => 'release_hold', 'hold_id' => $holdId, 'actor_id' => $actorId]);

        return DB::transaction(function () use ($holdId, $actorId, $expectedRunVersion, $operationKey, $fingerprint): Hold {
            $reference = Hold::query()->findOrFail($holdId);
            [$case, $run] = $this->lockRun((int) $reference->run_id);
            $hold = Hold::query()->lockForUpdate()->findOrFail($holdId);
            if ((int) $hold->run_id !== (int) $run->id) {
                throw new DomainException('The hold execution changed while the operation was being locked.');
            }
            $this->authorize($actorId, 'appraisal.workflow.hold', $case);
            if ($event = $this->replay($case, $operationKey, $fingerprint)) {
                return $this->replayedHold($run, $event);
            }
            $this->expectVersion($run->lock_version, $expectedRunVersion, 'run');
            if ($hold->released_at !== null) {
                throw new DomainException('This hold has already been released.');
            }
            $hold->released_by = $actorId;
            $hold->released_at = now();
            $hold->save();
            $this->bumpRunAndCase($run, $case);
            $this->record($case, $run, null, $actorId, 'workflow.hold_released', $operationKey, $fingerprint, ['run_id' => $run->id, 'hold_id' => $hold->id]);

            return $hold;
        }, 3);
    }

    public function pause(int $runId, int $actorId, int $expectedRunVersion, string $operationKey, string $reason): WorkflowRun
    {
        return $this->changeLifecycle($runId, $actorId, $expectedRunVersion, $operationKey, 'pause', $this->reason($reason));
    }

    public function resume(int $runId, int $actorId, int $expectedRunVersion, string $operationKey): WorkflowRun
    {
        return $this->changeLifecycle($runId, $actorId, $expectedRunVersion, $operationKey, 'resume');
    }

    private function changeLifecycle(int $runId, int $actorId, int $expectedRunVersion, string $operationKey, string $action, ?string $reason = null): WorkflowRun
    {
        $this->key($operationKey);
        $fingerprint = $this->fingerprint(['operation' => $action, 'run_id' => $runId, 'actor_id' => $actorId, 'reason' => $reason]);

        return DB::transaction(function () use ($runId, $actorId, $expectedRunVersion, $operationKey, $action, $fingerprint, $reason): WorkflowRun {
            [$case, $run] = $this->lockRun($runId);
            $this->authorize($actorId, 'appraisal.workflow.pause', $case);
            if ($event = $this->replay($case, $operationKey, $fingerprint)) {
                return $this->replayedRun($case, $event, $run->id);
            }
            $this->expectVersion($run->lock_version, $expectedRunVersion, 'run');
            $expected = $action === 'pause' ? 'active' : 'paused';
            if ($run->lifecycle !== $expected) {
                throw new DomainException('This lifecycle operation is not allowed from the current state.');
            }
            if ($action === 'resume') {
                $version = WorkflowVersion::query()->findOrFail($run->workflow_version_id);
                $this->registry->requireRuntime($version->runtime_contract);
            }
            // Resume restores active lifecycle; independent holds remain blocking.
            $run->lifecycle = $action === 'pause' ? 'paused' : 'active';
            $this->bumpRunAndCase($run, $case);
            $this->record($case, $run, null, $actorId, $action === 'pause' ? 'workflow.paused' : 'workflow.resumed', $operationKey, $fingerprint, ['run_id' => $run->id], $reason === null ? [] : ['reason' => $reason]);

            return $run;
        }, 3);
    }

    private function selectTransition(WorkflowVersion $version, WorkflowStep $definition, ExecutionContext $context, string $action, array $input): WorkflowTransition
    {
        $transitions = WorkflowTransition::query()->where('workflow_version_id', $version->id)->where('from_step_id', $definition->id)->where('action_key', $action)->orderBy('priority')->orderBy('id')->get();
        foreach ($transitions as $transition) {
            if (! in_array($transition->target_kind, ['step', 'end'], true)) {
                throw new DomainException('This runtime does not support resume_origin or side-task routing.');
            }
            if ($transition->target_kind === 'end' && (! $transition->guard_key || ! $transition->effect_key)) {
                throw new DomainException('An end transition requires a registered domain guard and effect.');
            }
            if ($transition->guard_key !== null && $transition->guard_key !== '') {
                $allowed = ($this->registry->guard($version->runtime_contract, $transition->guard_key))($context, $action, $input);
                if (! is_bool($allowed)) {
                    throw new DomainException('Workflow guards must return a boolean.');
                }
                if (! $allowed) {
                    continue;
                }
            }

            return $transition;
        }
        throw new DomainException('No allowed transition matches this action.');
    }

    private function createStep(WorkflowRun $run, WorkflowStep $definition, array $assignment, string $operationKey, ?StepInstance $origin = null): StepInstance
    {
        return StepInstance::create($assignment + [
            'run_id' => $run->id, 'step_definition_id' => $definition->id,
            'workflow_version_id' => $run->workflow_version_id, 'origin_instance_id' => $origin?->id,
            'state' => 'ready', 'entered_at' => now(), 'lock_version' => 0,
            'creation_key' => 'step:'.hash('sha256', $operationKey),
        ]);
    }

    private function closeWork(WorkflowRun $run, StepInstance $completed): void
    {
        $closedIds = [$completed->id];
        $steps = StepInstance::query()->where('run_id', $run->id)->where('id', '<>', $completed->id)->whereIn('state', self::OPEN_STATES)->orderBy('id')->lockForUpdate()->get();
        foreach ($steps as $step) {
            if (in_array($step->definition->scope, self::INDEPENDENT_SCOPES, true)) {
                continue;
            }
            $step->state = 'cancelled';
            $step->ended_at = now();
            $step->lock_version = (int) $step->lock_version + 1;
            $step->save();
            $closedIds[] = $step->id;
        }
        // Only the reserved reminder namespace is cancellable here. Result and
        // receipt notifications may be created by the same domain transaction.
        NotificationIntent::query()->where('run_id', $run->id)->whereIn('step_instance_id', $closedIds)
            ->where('rule_key', 'like', 'reminder.%')->where('state', 'pending')->whereNull('sms_log_id')
            ->update(['state' => 'cancelled']);
    }

    private function lockRun(int $runId): array
    {
        $reference = WorkflowRun::query()->findOrFail($runId);
        $case = CaseFile::query()->lockForUpdate()->findOrFail($reference->case_id);
        $run = WorkflowRun::query()->lockForUpdate()->findOrFail($runId);
        if ((int) $run->case_id !== (int) $case->id) {
            throw new DomainException('The execution case changed while the operation was being locked.');
        }

        return [$case, $run];
    }

    private function lockStep(int $instanceId): array
    {
        $reference = StepInstance::query()->findOrFail($instanceId);
        [$case, $run] = $this->lockRun((int) $reference->run_id);
        $step = StepInstance::query()->lockForUpdate()->findOrFail($instanceId);
        if ((int) $step->run_id !== (int) $run->id) {
            throw new DomainException('The step execution changed while the operation was being locked.');
        }

        return [$case, $run, $step];
    }

    private function runtimeVersion(WorkflowRun $run, StepInstance $step, WorkflowStep $definition): WorkflowVersion
    {
        if ((int) $step->workflow_version_id !== (int) $run->workflow_version_id || (int) $definition->workflow_version_id !== (int) $run->workflow_version_id) {
            throw new DomainException('The step must use the execution workflow version.');
        }
        $version = WorkflowVersion::query()->findOrFail($run->workflow_version_id);
        if ($version->state !== 'published' || $version->published_at === null) {
            throw new DomainException('This execution has no valid published workflow version.');
        }
        $this->registry->requireRuntime($version->runtime_contract);

        return $version;
    }

    private function requirePrimary(WorkflowRun $run, StepInstance $step, WorkflowStep $definition): void
    {
        $this->mainScope($definition);
        if ((int) $run->primary_step_instance_id !== (int) $step->id) {
            throw new DomainException('Only the primary main-service step can route this execution.');
        }
    }

    private function mainScope(WorkflowStep $definition): void
    {
        if (($definition->policy['is_primary'] ?? true) === false || ! in_array($definition->scope, ['main_service', 'information', 'delivery_coordination'], true)) {
            throw new DomainException('Side-task routing and standalone closed-run operations are not activated in this runtime.');
        }
    }

    private function applicantCommand(CaseFile $case, int $actorId, ?int $versionId, string $action): void
    {
        $version = $versionId === null ? null : WorkflowVersion::find($versionId);
        $allowed = ['start', 'appeal', 'withdraw'];
        if (in_array($version?->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true)) {
            $allowed = [...$allowed, 'choose_ravi', 'choose_ravi_held', 'choose_onsite', 'accept_quote', 'accept_included'];
        }
        if (in_array($version?->runtime_contract, ['ravi.review.v1', 'ravi.contract.v1'], true)) {
            $allowed = [...$allowed, 'technical_appeal', 'finish_appraisal'];
        }
        if ($version?->runtime_contract === 'ravi.contract.v1') {
            $allowed = [...$allowed, 'request_auction', 'applicant_signed'];
        }
        if ((int) $case->user_id !== $actorId || $version === null || ! in_array($version->runtime_contract, ['ravi.intake.v1', 'ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true)
            || (int) $case->initial_workflow_version_id !== (int) $version->id || ! in_array($action, $allowed, true)
            || ($version->policy_snapshot['applicant_commands'] ?? false) !== true) {
            throw new AuthorizationException('This applicant workflow command is not permitted.');
        }
    }

    private function authorize(int $actorId, string $ability, CaseFile $case, ?StepInstance $step = null): void
    {
        if (! $this->authorizer->knownAbility($ability)) {
            throw new DomainException('The requested workflow ability is not registered.');
        }
        $this->authorizer->authorize($actorId, $ability, $case, $step);
    }

    private function expectVersion(mixed $actual, int $expected, string $record): void
    {
        if ($expected < 0 || (int) $actual !== $expected) {
            throw new DomainException('The '.$record.' changed; reload before retrying with a new operation.');
        }
    }

    private function bumpCase(CaseFile $case): void
    {
        $case->lock_version = (int) $case->lock_version + 1;
        $case->save();
    }

    private function bumpRunAndCase(WorkflowRun $run, CaseFile $case): void
    {
        $run->lock_version = (int) $run->lock_version + 1;
        $run->save();
        $this->bumpCase($case);
    }

    private function replay(CaseFile $case, string $operationKey, string $fingerprint): ?CaseEvent
    {
        $event = CaseEvent::query()->where('operation_key', $operationKey)->first();
        if ($event !== null && ((int) $event->case_id !== (int) $case->id || ! hash_equals($fingerprint, (string) ($event->data['fingerprint'] ?? '')))) {
            throw new DomainException('This operation key belongs to a different request.');
        }

        return $event;
    }

    private function replayedRun(CaseFile $case, CaseEvent $event, ?int $expectedRunId = null): WorkflowRun
    {
        $id = $event->data['result']['run_id'] ?? null;
        if (! is_int($id) || ($expectedRunId !== null && $id !== $expectedRunId)) {
            throw new DomainException('The recorded operation has no matching execution result.');
        }
        $run = WorkflowRun::query()->lockForUpdate()->findOrFail($id);
        if ((int) $run->case_id !== (int) $case->id) {
            throw new DomainException('The recorded operation result belongs to another case.');
        }

        return $run;
    }

    private function replayedHold(WorkflowRun $run, CaseEvent $event): Hold
    {
        $id = $event->data['result']['hold_id'] ?? null;
        if (! is_int($id) || (int) ($event->data['result']['run_id'] ?? 0) !== (int) $run->id) {
            throw new DomainException('The recorded operation has no matching hold result.');
        }
        $hold = Hold::query()->lockForUpdate()->findOrFail($id);
        if ((int) $hold->run_id !== (int) $run->id) {
            throw new DomainException('The recorded hold belongs to another execution.');
        }

        return $hold;
    }

    private function record(CaseFile $case, WorkflowRun $run, ?StepInstance $step, int $actorId, string $kind, string $operationKey, string $fingerprint, array $result, array $metadata = []): void
    {
        CaseEvent::create([
            'case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step?->id,
            'actor_id' => $actorId, 'sequence_no' => (int) CaseEvent::query()->where('case_id', $case->id)->max('sequence_no') + 1,
            'kind' => $kind, 'operation_key' => $operationKey, 'occurred_at' => now(),
            'data' => ['fingerprint' => $fingerprint, 'result' => $result, 'metadata' => $metadata],
        ]);
    }

    private function resolveAssignment(WorkflowStep $definition, array $assignment): array
    {
        $queueId = array_key_exists('queue_id', $assignment) ? $assignment['queue_id'] : $definition->default_queue_id;
        $queue = $queueId === null ? null : WorkQueue::query()->findOrFail($queueId);
        if ($queue !== null && ! $queue->active) {
            throw ValidationException::withMessages(['queue_id' => 'The work queue is inactive.']);
        }
        $followupId = $assignment['followup_user_id'] ?? $queue?->followup_user_id;
        if ($followupId === null || ! isset($assignment['waiting_party'])) {
            throw ValidationException::withMessages(['assignment' => 'A follow-up owner and explicit waiting party are required.']);
        }
        $this->existingUser((int) $followupId, 'followup_user_id');
        if (($assignment['assigned_to'] ?? null) !== null) {
            $this->existingUser($assignment['assigned_to'], 'assigned_to');
        }

        return array_replace($assignment, ['queue_id' => $queue?->id, 'followup_user_id' => (int) $followupId]);
    }

    private function existingUser(int $id, string $field): void
    {
        $query = DB::table('users')->where('id', $id);
        if (Schema::hasColumn('users', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        if ($id < 1 || ! $query->exists()) {
            throw ValidationException::withMessages([$field => 'The assigned account does not exist or is deleted.']);
        }
    }

    private function assignmentPayload(array $assignment): array
    {
        if (array_diff(array_keys($assignment), ['queue_id', 'assigned_to', 'followup_user_id', 'waiting_party', 'mission_id', 'due_at'])) {
            throw ValidationException::withMessages(['assignment' => 'Unknown assignment fields are not accepted.']);
        }
        foreach (['queue_id', 'assigned_to', 'followup_user_id', 'mission_id'] as $field) {
            if (array_key_exists($field, $assignment) && $assignment[$field] !== null) {
                $id = filter_var($assignment[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || is_bool($assignment[$field]) || is_float($assignment[$field])) {
                    throw ValidationException::withMessages([$field => 'A positive integer identifier is required.']);
                }
                $assignment[$field] = $id;
            }
        }
        if (isset($assignment['waiting_party']) && ! in_array($assignment['waiting_party'], ['applicant', 'expert', 'staff', 'system'], true)) {
            throw ValidationException::withMessages(['waiting_party' => 'This waiting party is not supported.']);
        }
        if (array_key_exists('due_at', $assignment) && $assignment['due_at'] !== null) {
            if (! is_string($assignment['due_at']) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/', $assignment['due_at'])) {
                throw ValidationException::withMessages(['due_at' => 'An ISO 8601 timestamp with timezone is required.']);
            }
            try {
                $date = new DateTimeImmutable($assignment['due_at']);
            } catch (\Exception) {
                throw ValidationException::withMessages(['due_at' => 'A valid due timestamp is required.']);
            }
            if ($date::getLastErrors() !== false) {
                throw ValidationException::withMessages(['due_at' => 'A valid due timestamp is required.']);
            }
        }

        return $assignment;
    }

    private function key(string $key): void
    {
        $this->token($key, 'operation_key', 100);
    }

    private function token(string $value, string $field, int $max): void
    {
        if (strlen($value) > $max || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]*\z/', $value)) {
            throw ValidationException::withMessages([$field => 'A nonempty stable identifier within the supported length is required.']);
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 8000) {
            throw ValidationException::withMessages(['reason' => 'A nonempty reason within the supported length is required.']);
        }

        return $reason;
    }

    private function fingerprint(array $payload): string
    {
        try {
            $json = json_encode($this->canonical($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            throw ValidationException::withMessages(['input' => 'The operation input must be valid JSON data.']);
        }
        if (strlen($json) > 262144) {
            throw ValidationException::withMessages(['input' => 'The operation input exceeds the supported size.']);
        }

        return hash('sha256', $json);
    }

    private function canonical(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 20 || is_object($value) || is_resource($value)) {
            throw ValidationException::withMessages(['input' => 'Only bounded JSON data is accepted.']);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonical($item, $depth + 1);
        }

        return $value;
    }
}
