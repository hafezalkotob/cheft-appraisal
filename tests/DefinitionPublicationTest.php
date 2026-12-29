<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class DefinitionPublicationTest extends IsolatedDatabaseTestCase
{
    private DefinitionPublisher $publisher;

    private RuntimeRegistry $registry;

    private PublicationAuthorizer $authorizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new RuntimeRegistry;
        $this->registry->registerRuntime('ravi.v1')
            ->registerHandler('ravi.v1', 'review', 1, new PublicationHandler)
            ->registerHandler('ravi.v1', 'finish', 1, new PublicationHandler)
            ->registerGuard('ravi.v1', 'may_finish', fn (): bool => true)
            ->registerEffect('ravi.v1', 'finish', function (): void {});
        $this->authorizer = new PublicationAuthorizer;
        $this->publisher = new DefinitionPublisher($this->registry, $this->authorizer);
    }

    private function workflow(): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'ravi', 'name' => 'Ravi']);
        $version = $this->insert('appraisal_workflow_versions', [
            'workflow_id' => $workflow, 'version_no' => 1, 'runtime_contract' => 'ravi.v1',
            'policy_snapshot' => '{"entry_step_code":"review"}',
        ]);
        $review = $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $version, 'code' => 'review', 'phase_code' => 'review',
            'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'review', 'permission_key' => 'appraisal.review',
        ]);
        $finish = $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $version, 'code' => 'finish', 'phase_code' => 'result',
            'kind' => 'automatic', 'scope' => 'main_service', 'handler_key' => 'finish',
        ]);
        $advance = $this->insert('appraisal_workflow_transitions', [
            'workflow_version_id' => $version, 'from_step_id' => $review, 'action_key' => 'approve', 'to_step_id' => $finish,
        ]);
        $end = $this->insert('appraisal_workflow_transitions', [
            'workflow_version_id' => $version, 'from_step_id' => $finish, 'action_key' => 'complete',
            'target_kind' => 'end', 'guard_key' => 'may_finish', 'effect_key' => 'finish',
        ]);

        return compact('workflow', 'version', 'review', 'finish', 'advance', 'end');
    }

    public function test_valid_workflow_publishes_and_activation_does_not_move_existing_runs(): void
    {
        $g = $this->workflow();
        $published = $this->publisher->publishWorkflow($g['version'], 1, true);
        self::assertSame('published', $published->state);
        self::assertSame($g['version'], (int) DB::table('appraisal_workflows')->where('id', $g['workflow'])->value('active_version_id'));
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'PUBLISH-CASE']);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $g['version'], 'creation_key' => 'publication-test:run']);
        $newVersion = $this->insert('appraisal_workflow_versions', [
            'workflow_id' => $g['workflow'], 'version_no' => 2, 'runtime_contract' => 'ravi.v1',
            'policy_snapshot' => '{"entry_step_code":"finish"}',
        ]);
        $newStep = $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $newVersion, 'code' => 'finish', 'phase_code' => 'result',
            'kind' => 'automatic', 'scope' => 'main_service', 'handler_key' => 'finish',
        ]);
        $this->insert('appraisal_workflow_transitions', [
            'workflow_version_id' => $newVersion, 'from_step_id' => $newStep, 'action_key' => 'complete',
            'target_kind' => 'end', 'guard_key' => 'may_finish', 'effect_key' => 'finish',
        ]);
        $this->publisher->publishWorkflow($newVersion, 1, true);
        self::assertSame($g['version'], (int) DB::table('appraisal_workflow_runs')->where('id', $run)->value('workflow_version_id'));
        $this->publisher->activateWorkflow($g['version'], 1);
        self::assertSame($g['version'], (int) DB::table('appraisal_workflows')->where('id', $g['workflow'])->value('active_version_id'));
        self::assertSame($published->published_at->toDateTimeString(), $this->publisher->publishWorkflow($g['version'], 1)->published_at->toDateTimeString());
    }

    public function test_republication_requires_the_original_registry_contract(): void
    {
        $g = $this->workflow();
        $this->publisher->publishWorkflow($g['version'], 1);
        $publisher = new DefinitionPublisher(new RuntimeRegistry, $this->authorizer);
        $this->expectException(DomainException::class);
        $publisher->publishWorkflow($g['version'], 1);
    }

    public function test_unknown_exact_handler_version_is_rejected(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_steps')->where('id', $g['review'])->update(['handler_version' => 2]);
        $this->expectException(DomainException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_human_steps_require_a_known_permission_even_after_raw_insert(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_steps')->where('id', $g['review'])->update(['permission_key' => null]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_unknown_permissions_are_rejected(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_steps')->where('id', $g['review'])->update(['permission_key' => 'appraisal.unknown']);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_end_requires_both_explicit_guard_and_effect(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_transitions')->where('id', $g['end'])->update(['guard_key' => null]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_unreachable_steps_are_rejected(): void
    {
        $g = $this->workflow();
        $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $g['version'], 'code' => 'orphan', 'phase_code' => 'result',
            'kind' => 'automatic', 'scope' => 'main_service', 'handler_key' => 'finish',
        ]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_a_closed_cycle_without_a_route_to_end_is_rejected(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_transitions')->where('id', $g['end'])->update(['target_kind' => 'step', 'to_step_id' => $g['review']]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_an_unguarded_transition_cannot_shadow_a_guarded_candidate(): void
    {
        $g = $this->workflow();
        $this->insert('appraisal_workflow_transitions', [
            'workflow_version_id' => $g['version'], 'from_step_id' => $g['review'], 'action_key' => 'approve',
            'to_step_id' => $g['finish'], 'guard_key' => 'may_finish', 'priority' => 1,
        ]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }

    public function test_resume_origin_is_rejected_until_the_runtime_supports_it(): void
    {
        $g = $this->workflow();
        DB::table('appraisal_workflow_transitions')->where('id', $g['advance'])->update(['target_kind' => 'resume_origin', 'to_step_id' => null]);
        $this->expectException(ValidationException::class);
        $this->publisher->publishWorkflow($g['version'], 1);
    }
}

final class PublicationHandler implements StepHandler
{
    public function enter(ExecutionContext $context): void {}

    public function validate(ExecutionContext $context, string $action, array $input): void {}
}

final class PublicationAuthorizer implements WorkflowAuthorizer
{
    public bool $allowActivation = true;

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId !== 1 || ($ability === 'appraisal.definitions.activate' && ! $this->allowActivation)) {
            throw new AuthorizationException('Not authorized by test policy.');
        }
    }

    public function knownAbility(string $ability): bool
    {
        return in_array($ability, ['appraisal.review', 'appraisal.definitions.publish', 'appraisal.definitions.activate'], true);
    }
}
