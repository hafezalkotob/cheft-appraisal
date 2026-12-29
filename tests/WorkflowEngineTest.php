<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class WorkflowEngineTest extends IsolatedDatabaseTestCase
{
    private WorkflowEngine $engine;

    private RuntimeRegistry $registry;

    private EngineAuthorizer $authorizer;

    private EngineHandler $handler;

    private bool $failEffect;

    protected function setUp(): void
    {
        parent::setUp();
        $this->failEffect = false;
        $this->registry = new RuntimeRegistry;
        $this->authorizer = new EngineAuthorizer;
        $this->handler = new EngineHandler;
        foreach (['test.v1', 'test.v2'] as $contract) {
            $this->registry->registerRuntime($contract)
                ->registerHandler($contract, 'work', 1, $this->handler)
                ->registerGuard($contract, 'terminal', fn (ExecutionContext $context, string $action, array $input): bool => ($input['domain_verified'] ?? false) === true)
                ->registerEffect($contract, 'terminal', function (): void {
                    DB::table('users')->where('id', 1)->update(['name' => 'Domain effect']);
                    if ($this->failEffect) {
                        throw new DomainException('Simulated domain failure');
                    }
                });
        }
        $this->engine = new WorkflowEngine($this->registry, $this->authorizer);
    }

    private function graph(string $firstScope = 'main_service'): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'ravi', 'name' => 'Ravi']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'runtime_contract' => 'test.v1', 'policy_snapshot' => '{"entry_step_code":"intake"}']);
        $first = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'intake', 'phase_code' => 'intake', 'kind' => 'human', 'scope' => $firstScope, 'handler_key' => 'work', 'permission_key' => 'appraisal.intake']);
        $second = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'result', 'phase_code' => 'result', 'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'work', 'permission_key' => 'appraisal.review']);
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $first, 'action_key' => 'approve', 'to_step_id' => $second]);
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $second, 'action_key' => 'complete', 'target_kind' => 'end', 'guard_key' => 'terminal', 'effect_key' => 'terminal']);
        (new DefinitionPublisher($this->registry, $this->authorizer))->publishWorkflow($version, 1, true);
        $case = $this->caseFile('CASE-A');

        return compact('workflow', 'version', 'first', 'second', 'case');
    }

    private function caseFile(string $tracking): int
    {
        return $this->insert('appraisal_cases', ['tracking' => $tracking, 'user_id' => 2, 'category_id' => 1]);
    }

    private function assignment(): array
    {
        return ['followup_user_id' => 1, 'assigned_to' => 1, 'waiting_party' => 'staff'];
    }

    private function start(array $g): WorkflowRun
    {
        return $this->engine->startMain($g['case'], 'ravi', 1, 0, 'start:1', $this->assignment());
    }

    private function advance(WorkflowRun $run, string $operation = 'advance:1', array $input = []): WorkflowRun
    {
        return $this->engine->transition($run->primary_step_instance_id, 'approve', $input, 1, $run->lock_version, 0, $operation, $this->assignment());
    }

    private function complete(WorkflowRun $run): WorkflowRun
    {
        return $this->engine->transition($run->primary_step_instance_id, 'complete', ['closure_reason' => 'appraised_only', 'domain_verified' => true], 1, $run->lock_version, 0, 'complete:1');
    }

    private function rejects(string $exception, callable $call): void
    {
        try {
            $call();
            self::fail('Expected '.$exception);
        } catch (\Throwable $error) {
            self::assertInstanceOf($exception, $error, $error->getMessage());
        }
    }

    public function test_start_is_atomic_and_replay_does_not_create_new_work(): void
    {
        $g = $this->graph();
        $run = $this->start($g);
        self::assertSame($run->id, $this->start($g)->id);
        self::assertSame(1, WorkflowRun::count());
        self::assertSame(1, StepInstance::count());
        self::assertSame(1, DB::table('appraisal_case_events')->count());
        self::assertSame(1, (int) CaseFile::findOrFail($g['case'])->lock_version);
        self::assertCount(1, $this->handler->entered);
        self::assertSame($g['version'], (int) $run->workflow_version_id);
    }

    public function test_same_case_cannot_start_a_second_main_run_with_another_key(): void
    {
        $g = $this->graph();
        $this->start($g);
        $this->rejects(DomainException::class, fn () => $this->engine->startMain($g['case'], 'ravi', 1, 1, 'start:2', $this->assignment()));
        self::assertSame(1, WorkflowRun::count());
    }

    public function test_permission_is_checked_on_replay_and_before_any_mutation(): void
    {
        $g = $this->graph();
        $this->authorizer->denied[] = 'appraisal.workflow.start';
        $this->rejects(AuthorizationException::class, fn () => $this->start($g));
        self::assertSame(0, WorkflowRun::count());
        $this->authorizer->denied = [];
        $this->start($g);
        $this->authorizer->denied[] = 'appraisal.workflow.start';
        $this->rejects(AuthorizationException::class, fn () => $this->start($g));
        self::assertSame(1, WorkflowRun::count());
    }

    public function test_cross_case_operation_key_reuse_is_rejected(): void
    {
        $g = $this->graph();
        $this->start($g);
        $second = $this->caseFile('CASE-B');
        $this->rejects(DomainException::class, fn () => $this->engine->startMain($second, 'ravi', 1, 0, 'start:1', $this->assignment()));
        self::assertNull(CaseFile::findOrFail($second)->main_run_id);
    }

    public function test_stale_case_run_and_step_versions_do_not_mutate(): void
    {
        $g = $this->graph();
        $this->rejects(DomainException::class, fn () => $this->engine->startMain($g['case'], 'ravi', 1, 9, 'wrong:start', $this->assignment()));
        $run = $this->start($g);
        $this->rejects(DomainException::class, fn () => $this->engine->transition($run->primary_step_instance_id, 'approve', [], 1, 9, 0, 'wrong:run', $this->assignment()));
        $this->rejects(DomainException::class, fn () => $this->engine->transition($run->primary_step_instance_id, 'approve', [], 1, 0, 9, 'wrong:step', $this->assignment()));
        self::assertSame(1, StepInstance::count());
        self::assertSame(0, $run->fresh()->lock_version);
    }

    public function test_transition_replay_accepts_reordered_input_but_rejects_different_content(): void
    {
        $g = $this->graph();
        $run = $this->start($g);
        $original = $run->primary_step_instance_id;
        $next = $this->advance($run, input: ['a' => 1, 'b' => ['x' => 2, 'y' => 3]]);
        $replay = $this->engine->transition($original, 'approve', ['b' => ['y' => 3, 'x' => 2], 'a' => 1], 1, 0, 0, 'advance:1', $this->assignment());
        self::assertSame($next->primary_step_instance_id, $replay->primary_step_instance_id);
        self::assertSame(2, StepInstance::count());
        self::assertSame(2, DB::table('appraisal_case_events')->count());
        self::assertSame('completed', StepInstance::findOrFail($original)->state);
        $this->rejects(DomainException::class, fn () => $this->engine->transition($original, 'approve', ['a' => 2], 1, 0, 0, 'advance:1', $this->assignment()));
        self::assertSame(1, $next->fresh()->lock_version);
    }

    public function test_assignment_and_step_permissions_are_checked_under_the_locked_operation(): void
    {
        $g = $this->graph();
        $run = $this->engine->startMain($g['case'], 'ravi', 1, 0, 'start:1', ['followup_user_id' => 1, 'assigned_to' => 2, 'waiting_party' => 'expert']);
        $this->authorizer->denied[] = 'appraisal.workflow.override_assignment';
        $this->rejects(AuthorizationException::class, fn () => $this->advance($run));
        $this->authorizer->denied = ['appraisal.intake'];
        $this->rejects(AuthorizationException::class, fn () => $this->advance($run));
        self::assertSame(1, StepInstance::count());
    }

    public function test_main_hold_blocks_normal_primary_work_and_release_preserves_other_holds(): void
    {
        $g = $this->graph('information');
        $run = $this->start($g);
        $first = $this->engine->openHold($run->id, 1, 0, 'hold:1', 'withdrawal', 'main_service', 'Waiting decision');
        $second = $this->engine->openHold($run->id, 1, 1, 'hold:2', 'review', 'main_service', 'Independent review');
        self::assertSame($first->id, $this->engine->openHold($run->id, 1, 0, 'hold:1', 'withdrawal', 'main_service', 'Waiting decision')->id);
        $this->rejects(DomainException::class, fn () => $this->advance($run->fresh()));
        $this->engine->releaseHold($first->id, 1, 2, 'release:1');
        self::assertNull($second->fresh()->released_at);
        $this->rejects(DomainException::class, fn () => $this->advance($run->fresh()));
        $this->engine->releaseHold($second->id, 1, 3, 'release:2');
        self::assertSame(1, StepInstance::count());
        self::assertSame(2, $this->advance($run->fresh())->steps()->count());
    }

    public function test_targeted_hold_cannot_reference_work_in_another_run(): void
    {
        $g = $this->graph('information');
        $first = $this->start($g);
        $other = $this->engine->startMain($this->caseFile('CASE-B'), 'ravi', 1, 0, 'start:2', $this->assignment());
        $this->rejects(DomainException::class, fn () => $this->engine->openHold($first->id, 1, 0, 'hold:wrong', 'information', 'information', 'Wrong target', $other->primary_step_instance_id));
        self::assertSame(0, Hold::count());
    }

    public function test_pause_resume_is_explicit_and_does_not_release_holds(): void
    {
        $g = $this->graph();
        $run = $this->start($g);
        $hold = $this->engine->openHold($run->id, 1, 0, 'hold:1', 'review', 'main_service', 'Review');
        $paused = $this->engine->pause($run->id, 1, 1, 'pause:1', 'Applicant requested time');
        self::assertSame('paused', $paused->lifecycle);
        self::assertSame('Applicant requested time', json_decode(DB::table('appraisal_case_events')->where('operation_key', 'pause:1')->value('data'), true)['metadata']['reason']);
        $this->rejects(DomainException::class, fn () => $this->advance($paused));
        $active = $this->engine->resume($run->id, 1, 2, 'resume:1');
        self::assertSame('active', $active->lifecycle);
        self::assertNull($hold->fresh()->released_at);
        $this->rejects(DomainException::class, fn () => $this->advance($active));
        self::assertSame($active->lock_version, $this->engine->resume($run->id, 1, 0, 'resume:1')->lock_version);
    }

    public function test_terminal_guard_failure_does_not_close_or_apply_effects(): void
    {
        $g = $this->graph();
        $run = $this->advance($this->start($g));
        $this->rejects(DomainException::class, fn () => $this->engine->transition($run->primary_step_instance_id, 'complete', ['closure_reason' => 'rejected'], 1, 1, 0, 'close:invalid'));
        self::assertSame('active', $run->fresh()->lifecycle);
        self::assertSame('Test staff', DB::table('users')->where('id', 1)->value('name'));
    }

    public function test_domain_effect_failure_rolls_back_step_run_and_domain_writes(): void
    {
        $g = $this->graph();
        $run = $this->advance($this->start($g));
        $this->failEffect = true;
        $this->rejects(DomainException::class, fn () => $this->complete($run));
        self::assertSame('active', $run->fresh()->lifecycle);
        self::assertSame('ready', $run->primaryStep->state);
        self::assertSame('Test staff', DB::table('users')->where('id', 1)->value('name'));
        self::assertFalse(DB::table('appraisal_case_events')->where('operation_key', 'complete:1')->exists());
        $this->failEffect = false;
        self::assertSame('closed', $this->complete($run->fresh())->lifecycle);
    }

    public function test_handler_enter_failure_rolls_back_entire_transition(): void
    {
        $g = $this->graph();
        $run = $this->start($g);
        $this->handler->failCode = 'result';
        $this->rejects(DomainException::class, fn () => $this->advance($run));
        self::assertSame(1, StepInstance::count());
        self::assertSame('ready', StepInstance::findOrFail($run->primary_step_instance_id)->state);
        self::assertSame(0, $run->fresh()->lock_version);
        self::assertSame('Test staff', DB::table('users')->where('id', 1)->value('name'));
    }

    public function test_close_preserves_independent_work_and_cannot_be_resumed(): void
    {
        $g = $this->graph();
        $run = $this->advance($this->start($g));
        $sideIds = [];
        foreach (['delivery_coordination', 'custody_actual', 'financial_reconciliation', 'official_followup'] as $index => $scope) {
            $definition = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $g['version'], 'code' => 'side.'.$index, 'phase_code' => 'side', 'kind' => 'human', 'scope' => $scope, 'handler_key' => 'work', 'permission_key' => 'appraisal.receive']);
            $sideIds[$scope] = $this->insert('appraisal_step_instances', ['run_id' => $run->id, 'step_definition_id' => $definition, 'workflow_version_id' => $g['version'], 'followup_user_id' => 1, 'waiting_party' => 'staff', 'entered_at' => self::TIME, 'creation_key' => 'side:'.$index]);
        }
        $eventId = DB::table('appraisal_case_events')->where('case_id', $g['case'])->value('id');
        $intentBase = ['case_id' => $g['case'], 'run_id' => $run->id, 'event_id' => $eventId, 'rule_key' => 'reminder.waiting', 'rule_version' => 1, 'recipient_user_id' => 2, 'recipient_snapshot' => 'opaque-fixture', 'template_values' => 'opaque-fixture', 'channel' => 'sms', 'available_at' => self::TIME];
        $cancelIntent = $this->insert('appraisal_notification_intents', $intentBase + ['step_instance_id' => $sideIds['delivery_coordination'], 'occurrence_key' => 'delivery', 'operation_key' => 'notify:delivery']);
        $keepIntent = $this->insert('appraisal_notification_intents', $intentBase + ['step_instance_id' => $sideIds['custody_actual'], 'occurrence_key' => 'custody', 'operation_key' => 'notify:custody']);
        $resultIntent = $this->insert('appraisal_notification_intents', array_replace($intentBase, ['step_instance_id' => $run->primary_step_instance_id, 'rule_key' => 'result.final', 'occurrence_key' => 'result', 'operation_key' => 'notify:result']));
        $closed = $this->complete($run);
        self::assertSame('closed', $closed->lifecycle);
        self::assertSame('appraised_only', $closed->closure_reason);
        self::assertNull($closed->primary_step_instance_id);
        self::assertSame('cancelled', StepInstance::findOrFail($sideIds['delivery_coordination'])->state);
        self::assertSame('ready', StepInstance::findOrFail($sideIds['custody_actual'])->state);
        self::assertSame('ready', StepInstance::findOrFail($sideIds['financial_reconciliation'])->state);
        self::assertSame('ready', StepInstance::findOrFail($sideIds['official_followup'])->state);
        self::assertSame('cancelled', DB::table('appraisal_notification_intents')->where('id', $cancelIntent)->value('state'));
        self::assertSame('pending', DB::table('appraisal_notification_intents')->where('id', $keepIntent)->value('state'));
        self::assertSame('pending', DB::table('appraisal_notification_intents')->where('id', $resultIntent)->value('state'));
        $this->rejects(DomainException::class, fn () => $this->engine->resume($closed->id, 1, $closed->lock_version, 'resume:closed'));
        self::assertSame('closed', $closed->fresh()->lifecycle);
    }

    public function test_publishing_a_new_version_changes_new_cases_only(): void
    {
        $g = $this->graph();
        $old = $this->start($g);
        $newVersion = $this->insert('appraisal_workflow_versions', ['workflow_id' => $g['workflow'], 'version_no' => 2, 'runtime_contract' => 'test.v2', 'policy_snapshot' => '{"entry_step_code":"new.intake"}']);
        $newStep = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $newVersion, 'code' => 'new.intake', 'phase_code' => 'intake', 'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'work', 'permission_key' => 'appraisal.intake']);
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $newVersion, 'from_step_id' => $newStep, 'action_key' => 'complete', 'target_kind' => 'end', 'guard_key' => 'terminal', 'effect_key' => 'terminal']);
        (new DefinitionPublisher($this->registry, $this->authorizer))->publishWorkflow($newVersion, 1, true);
        $fresh = $this->engine->startMain($this->caseFile('CASE-B'), 'ravi', 1, 0, 'start:2', $this->assignment());
        self::assertSame($newVersion, (int) $fresh->workflow_version_id);
        self::assertSame($g['version'], (int) $this->advance($old)->workflow_version_id);
        self::assertSame($g['version'], (int) $old->fresh()->workflow_version_id);
    }

    public function test_missing_assignment_owner_is_rejected_without_partial_run(): void
    {
        $g = $this->graph();
        $this->rejects(ValidationException::class, fn () => $this->engine->startMain($g['case'], 'ravi', 1, 0, 'start:bad', ['waiting_party' => 'staff']));
        self::assertSame(0, WorkflowRun::count());
        self::assertNull(CaseFile::findOrFail($g['case'])->main_run_id);
    }

    public function test_active_queue_provides_followup_owner_but_deleted_accounts_are_rejected(): void
    {
        $g = $this->graph();
        $queue = $this->insert('appraisal_work_queues', ['code' => 'intake', 'name' => 'Intake', 'active' => true, 'followup_user_id' => 1]);
        $run = $this->engine->startMain($g['case'], 'ravi', 1, 0, 'start:queue', ['queue_id' => $queue, 'waiting_party' => 'staff']);
        self::assertSame(1, (int) $run->primaryStep->followup_user_id);
        DB::table('users')->where('id', 2)->update(['deleted_at' => self::TIME]);
        $this->rejects(ValidationException::class, fn () => $this->engine->transition($run->primary_step_instance_id, 'approve', [], 1, 0, 0, 'advance:deleted', ['followup_user_id' => 1, 'assigned_to' => 2, 'waiting_party' => 'expert']));
        self::assertSame(1, StepInstance::count());
    }

    public function test_engine_events_keep_only_fingerprint_and_explicit_metadata(): void
    {
        $g = $this->graph();
        $this->advance($this->start($g), input: ['private_note' => 'do-not-copy-into-history']);
        $raw = DB::table('appraisal_case_events')->where('operation_key', 'advance:1')->value('data');
        self::assertStringNotContainsString('do-not-copy-into-history', $raw);
        self::assertSame(64, strlen(json_decode($raw, true)['fingerprint']));
        self::assertSame([1, 2], DB::table('appraisal_case_events')->orderBy('sequence_no')->pluck('sequence_no')->all());
    }

    public function test_registry_rejects_replacement_and_unknown_exact_handler_versions(): void
    {
        $this->rejects(DomainException::class, fn () => $this->registry->registerRuntime('test.v1'));
        $this->rejects(DomainException::class, fn () => $this->registry->registerHandler('test.v1', 'work', 1, new EngineHandler));
        $this->rejects(DomainException::class, fn () => $this->registry->handler('test.v1', 'work', 2));
        $this->rejects(DomainException::class, fn () => $this->registry->handler('test.missing', 'work', 1));
    }

    public function test_return_to_an_earlier_definition_creates_a_fresh_step_identity(): void
    {
        $g = $this->graph();
        // Raw fixture adds an otherwise valid back edge; production published versions stay immutable.
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $g['version'], 'from_step_id' => $g['second'], 'action_key' => 'revisit', 'to_step_id' => $g['first']]);
        $start = $this->start($g);
        $original = $start->primary_step_instance_id;
        $second = $this->advance($start);
        $back = $this->engine->transition($second->primary_step_instance_id, 'revisit', [], 1, 1, 0, 'revisit:1', $this->assignment());
        self::assertNotSame($original, $back->primary_step_instance_id);
        self::assertSame($g['first'], (int) $back->primaryStep->step_definition_id);
        self::assertSame('completed', StepInstance::findOrFail($original)->state);
        self::assertSame(3, StepInstance::count());
    }

    public function test_handler_validation_failure_keeps_the_current_step_open(): void
    {
        $g = $this->graph();
        $run = $this->start($g);
        $this->rejects(DomainException::class, fn () => $this->advance($run, input: ['invalid' => true]));
        self::assertSame('ready', $run->primaryStep->state);
        self::assertSame(0, $run->fresh()->lock_version);
        self::assertSame(1, DB::table('appraisal_case_events')->count());
    }

    public function test_guards_select_a_declared_fallback_in_priority_order(): void
    {
        $g = $this->graph();
        $this->registry->registerGuard('test.v1', 'decline', fn (): bool => false);
        $transition = DB::table('appraisal_workflow_transitions')->where('from_step_id', $g['first'])->first();
        DB::table('appraisal_workflow_transitions')->where('id', $transition->id)->update(['priority' => 1]);
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $g['version'], 'from_step_id' => $g['first'], 'action_key' => 'approve', 'to_step_id' => $g['first'], 'guard_key' => 'decline', 'priority' => 0]);
        $run = $this->advance($this->start($g));
        self::assertSame($g['second'], (int) $run->primaryStep->step_definition_id);
    }

    public function test_empty_runtime_registry_prevents_start_and_advance(): void
    {
        $g = $this->graph();
        $unavailable = new WorkflowEngine(new RuntimeRegistry, $this->authorizer);
        $this->rejects(DomainException::class, fn () => $unavailable->startMain($g['case'], 'ravi', 1, 0, 'start:unavailable', $this->assignment()));
        self::assertSame(0, WorkflowRun::count());
        $run = $this->start($g);
        $this->rejects(DomainException::class, fn () => $unavailable->transition($run->primary_step_instance_id, 'approve', [], 1, 0, 0, 'advance:unavailable', $this->assignment()));
        self::assertSame(1, StepInstance::count());
    }
}

final class EngineAuthorizer implements WorkflowAuthorizer
{
    public array $denied = [];

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId !== 1 || in_array($ability, $this->denied, true)) {
            throw new AuthorizationException('Test actor is not authorized.');
        }
    }

    public function knownAbility(string $ability): bool
    {
        return str_starts_with($ability, 'appraisal.');
    }
}

final class EngineHandler implements StepHandler
{
    public array $entered = [];

    public ?string $failCode = null;

    public function enter(ExecutionContext $context): void
    {
        $code = $context->step->definition->code;
        if ($code === $this->failCode) {
            DB::table('users')->where('id', 1)->update(['name' => 'Rolled back enter']);
            throw new DomainException('Simulated entry failure');
        }
        $this->entered[] = $context->step->id;
    }

    public function validate(ExecutionContext $context, string $action, array $input): void
    {
        if (($input['invalid'] ?? false) === true) {
            throw new DomainException('Domain validation rejected this input.');
        }
    }
}
