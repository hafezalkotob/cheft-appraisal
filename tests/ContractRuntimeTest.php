<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Contracts\ContractDefinitionFactory;
use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Cheft\Appraisal\Review\ReviewDefinitionFactory;
use Cheft\Appraisal\Review\ReviewRuntime;
use Cheft\Appraisal\Review\ReviewWork;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

/** Runtime plumbing only, with in-memory SQLite and no application or transport bootstrap. */
final class ContractRuntimeTest extends IsolatedDatabaseTestCase
{
    private RuntimeRegistry $registry;

    private ContractRuntimeAuthorizer $authorizer;

    private DefinitionFactory $intakeFactory;

    private OperationsDefinitionFactory $operationsFactory;

    private ReviewDefinitionFactory $reviewFactory;

    private ContractDefinitionFactory $contractFactory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = new ContractRuntimeAuthorizer;
        $access = new CaseAccess($this->authorizer);
        $intake = new IntakeRuntime($access);
        $operations = new OperationsRuntime($intake);
        $review = new ReviewRuntime($intake, $operations);
        $this->registry = new RuntimeRegistry;
        $intake->register($this->registry);
        $operations->register($this->registry);
        $review->register($this->registry);
        (new ContractRuntime($review))->register($this->registry);
        $this->intakeFactory = new DefinitionFactory($access);
        $this->operationsFactory = new OperationsDefinitionFactory($this->intakeFactory, $access);
        $this->reviewFactory = new ReviewDefinitionFactory($this->operationsFactory);
        $this->contractFactory = new ContractDefinitionFactory($this->reviewFactory, $access);
    }

    private function fees(): array
    {
        return [['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => '1'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => '1']];
    }

    private function draftContract(): WorkflowVersion
    {
        [$appraisalFee, $visitFee] = $this->fees();

        return $this->contractFactory->draft(1, 1, 24, 1, 1, $appraisalFee, $visitFee, 1, 1);
    }

    public function test_all_four_runtime_factories_publish_without_replacing_prior_contracts(): void
    {
        [$appraisalFee, $visitFee] = $this->fees();
        $versions = [
            IntakeRuntime::CONTRACT => $this->intakeFactory->draft(1, 1, 24),
            OperationsRuntime::CONTRACT => $this->operationsFactory->draft(1, 1, 24, 1, 1, $appraisalFee, $visitFee),
            ReviewRuntime::CONTRACT => $this->reviewFactory->draft(1, 1, 24, 1, 1, $appraisalFee, $visitFee),
            ContractRuntime::CONTRACT => $this->draftContract(),
        ];
        $publisher = new DefinitionPublisher($this->registry, $this->authorizer);
        foreach ($versions as $contract => $version) {
            $published = $publisher->publishWorkflow($version->id, 1, true);
            self::assertSame($contract, $published->runtime_contract);
            self::assertSame('published', $published->state);
            IntakeRuntime::assertVersion($published);
        }
        foreach ($versions as $contract => $version) {
            self::assertSame($contract, $version->fresh()->runtime_contract);
        }
        $contract = $versions[ContractRuntime::CONTRACT];
        $official = $contract->steps()->where('code', 'official.requested')->firstOrFail();
        self::assertSame('official_followup', $official->scope);
        self::assertFalse($official->policy['is_primary']);
        self::assertSame('appraisal.services.official.followup', $official->permission_key);
        self::assertSame(1, $contract->policy_snapshot['contract_manager_id']);
        self::assertSame(1, $contract->policy_snapshot['official_followup_id']);
    }

    public function test_contract_publication_rejects_an_official_side_with_a_different_authority(): void
    {
        $version = $this->draftContract();
        $version->steps()->where('code', 'official.requested')->firstOrFail()
            ->forceFill(['permission_key' => 'appraisal.cases.view'])->save();
        $this->expectException(ValidationException::class);
        (new DefinitionPublisher($this->registry, $this->authorizer))->publishWorkflow($version->id, 1, true);
    }

    public function test_applicant_contract_commands_are_enabled_only_for_the_contract_runtime(): void
    {
        // The fixture handler deliberately has no domain behavior: this test
        // exercises the engine's applicant boundary, not contract authorization.
        $registry = new RuntimeRegistry;
        $handler = new ContractRuntimeBoundaryHandler;
        foreach ([IntakeRuntime::CONTRACT, OperationsRuntime::CONTRACT, ReviewRuntime::CONTRACT, ContractRuntime::CONTRACT] as $contract) {
            $registry->registerRuntime($contract)->registerHandler($contract, 'boundary', 1, $handler);
        }
        $engine = new WorkflowEngine($registry, $this->authorizer);
        foreach ([IntakeRuntime::CONTRACT, OperationsRuntime::CONTRACT, ReviewRuntime::CONTRACT, ContractRuntime::CONTRACT] as $index => $contract) {
            foreach (['request_auction', 'applicant_signed'] as $action) {
                $key = $index.'-'.$action;
                $workflow = $this->insert('appraisal_workflows', ['code' => 'boundary-'.$key, 'name' => 'Boundary']);
                $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1,
                    'runtime_contract' => $contract, 'state' => 'published', 'published_at' => self::TIME,
                    'policy_snapshot' => json_encode(['entry_step_code' => 'choice', 'applicant_commands' => true])]);
                $choice = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'choice', 'phase_code' => 'contract',
                    'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'boundary', 'policy' => json_encode(['applicant_actions' => [$action]])]);
                $next = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'next', 'phase_code' => 'contract',
                    'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'boundary']);
                $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $choice, 'to_step_id' => $next, 'action_key' => $action]);
                $case = $this->insert('appraisal_cases', ['tracking' => 'BOUNDARY-'.$key, 'user_id' => 2, 'category_id' => 1,
                    'initial_workflow_version_id' => $version]);
                $assignment = ['assigned_to' => 2, 'followup_user_id' => 1, 'waiting_party' => 'applicant'];
                $run = $engine->startMain($case, 'boundary-'.$key, 2, 0, 'start:'.$key, $assignment, $version, true);
                try {
                    $advanced = $engine->transition($run->primary_step_instance_id, $action, [], 2, 0, 0, 'advance:'.$key, $assignment, true);
                    self::assertSame(ContractRuntime::CONTRACT, $contract);
                    self::assertSame($next, (int) $advanced->primaryStep->step_definition_id);
                    $caseFile = CaseFile::findOrFail($case);
                    ReviewWork::active($caseFile, $advanced, $advanced->primaryStep, ['next']);
                } catch (AuthorizationException) {
                    self::assertNotSame(ContractRuntime::CONTRACT, $contract);
                    self::assertSame(0, $run->fresh()->lock_version);
                    self::assertSame('ready', $run->primaryStep->fresh()->state);
                }
            }
        }
    }
}

final class ContractRuntimeAuthorizer implements WorkflowAuthorizer
{
    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId !== 1) {
            throw new AuthorizationException;
        }
    }

    public function knownAbility(string $ability): bool
    {
        return str_starts_with($ability, 'appraisal.');
    }
}

final class ContractRuntimeBoundaryHandler implements StepHandler
{
    public function enter(ExecutionContext $context): void {}

    public function validate(ExecutionContext $context, string $action, array $input): void {}
}
