<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Contracts\ContractWork;
use Cheft\Appraisal\Contracts\ServiceRequests;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Review\ResultService;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class ContractRequestsTest extends IsolatedDatabaseTestCase
{
    use ContractRequestFixture;

    private ServiceRequests $requests;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::installContractUsers();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContractWork();
        $this->requests = new ServiceRequests($this->access);
    }

    private function request(array $g, string $type = 'official', string $key = 'service:official', int $actor = 2): ServiceRequest
    {
        $run = WorkflowRun::findOrFail($g['run']);
        $step = $run->primaryStep;

        return $this->requests->request($g['case'], $actor, $type, $run->lock_version, $step->lock_version, $key);
    }

    public function test_official_request_creates_only_independent_assigned_followup_and_preserves_main_work(): void
    {
        $g = $this->contractGraph();
        $request = $this->request($g);
        $followup = $request->fulfillmentRun;
        self::assertSame('requested', $request->state);
        self::assertSame(3, $request->followup_user_id);
        self::assertSame('followup', $followup->kind);
        self::assertSame('active', $followup->lifecycle);
        self::assertSame($g['version'], (int) $followup->workflow_version_id);
        self::assertSame($g['step'], (int) WorkflowRun::findOrFail($g['run'])->primary_step_instance_id);
        self::assertSame($g['run'], (int) CaseFile::findOrFail($g['case'])->main_run_id);
        self::assertSame(1, $followup->steps()->count());
        self::assertSame('official.requested', $followup->primaryStep->definition->code);
        self::assertSame(3, (int) $followup->primaryStep->assigned_to);
        self::assertSame('ready', $followup->primaryStep->state);
        self::assertSame(0, $request->contracts()->count());
    }

    public function test_replay_and_new_keys_return_same_request_without_duplicate_work_or_version_bump(): void
    {
        $g = $this->contractGraph();
        $request = $this->request($g);
        self::assertSame($request->id, $this->requests->request($g['case'], 2, 'official', 0, 0, 'service:official')->id);
        self::assertSame($request->id, $this->requests->request($g['case'], 2, 'official', 0, 0, 'service:official-repeat')->id);
        self::assertSame(1, ServiceRequest::count());
        self::assertSame(2, WorkflowRun::count());
        self::assertSame(1, WorkflowRun::findOrFail($g['run'])->lock_version);
        $this->rejects(DomainException::class, fn () => $this->request($g, 'auction', 'service:official'));
        self::assertSame(1, ServiceRequest::count());
    }

    public function test_auction_advances_once_and_official_remains_independently_requestable_after_auction_choice(): void
    {
        $g = $this->contractGraph();
        $auction = $this->request($g, 'auction', 'service:auction');
        self::assertSame('contracting', $auction->state);
        self::assertNull($auction->fulfillment_run_id);
        $run = WorkflowRun::findOrFail($g['run']);
        self::assertSame('contract.draft', $run->primaryStep->definition->code);
        self::assertSame(1, (int) $run->primaryStep->assigned_to);
        $primary = (int) $run->primary_step_instance_id;
        $official = $this->request($g);
        self::assertSame($auction->certificate_id, $official->certificate_id);
        self::assertSame($auction->artwork_id, $official->artwork_id);
        self::assertSame($primary, (int) $run->refresh()->primary_step_instance_id);
        self::assertSame($auction->id, $this->request($g, 'auction', 'service:auction-repeat')->id);
        self::assertSame(2, ServiceRequest::count());
        self::assertSame(1, DB::table('appraisal_decisions')->where('type', 'contract.request_auction')->count());
    }

    public function test_only_active_verified_owner_can_request_and_replay_requires_current_identity_authority(): void
    {
        $g = $this->contractGraph();
        $this->rejects(AuthorizationException::class, fn () => $this->request($g, actor: 1));
        DB::table('users')->where('id', 2)->update(['mobile_verified_at' => null]);
        $this->rejects(AuthorizationException::class, fn () => $this->request($g));
        DB::table('users')->where('id', 2)->update(['mobile_verified_at' => self::TIME]);
        $this->request($g);
        DB::table('users')->where('id', 2)->update(['restricted_at' => self::TIME]);
        $this->rejects(AuthorizationException::class, fn () => $this->request($g));
        self::assertSame(1, ServiceRequest::count());
    }

    public function test_stale_versions_paused_or_held_work_and_invalid_certificate_create_no_request(): void
    {
        $g = $this->contractGraph();
        $this->rejects(ValidationException::class, fn () => $this->requests->request($g['case'], 2, 'official', 99, 0, 'service:stale'));
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'paused']);
        $this->rejects(DomainException::class, fn () => $this->request($g));
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'active']);
        $hold = $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'information',
            'scope' => 'main_service', 'reason' => 'Review required', 'opened_at' => self::TIME]);
        $this->rejects(DomainException::class, fn () => $this->request($g));
        DB::table('appraisal_holds')->where('id', $hold)->delete();
        $this->results->blocked = true;
        $this->rejects(DomainException::class, fn () => $this->request($g));
        $this->results->blocked = false;
        DB::table('appraisal_certificates')->where('id', $g['certificate'])->update(['status' => 'revoked']);
        $this->rejects(DomainException::class, fn () => $this->request($g));
        self::assertSame(0, ServiceRequest::count());
    }

    public function test_followup_permission_is_current_and_failure_rolls_back_without_fabricated_completion(): void
    {
        $g = $this->contractGraph();
        $this->authorizer->permissions[3] = ['appraisal.cases.view'];
        $this->rejects(DomainException::class, fn () => $this->request($g));
        self::assertSame(0, ServiceRequest::count());
        self::assertSame(1, WorkflowRun::count());
        $this->authorizer->permissions[3][] = 'appraisal.services.official.followup';
        $request = $this->request($g);
        $this->rejects(\InvalidArgumentException::class, fn () => $request->forceFill(['state' => 'completed'])->save());
        self::assertSame('requested', $request->fresh()->state);
    }

    public function test_service_parent_and_fulfillment_link_are_immutable_even_through_stale_model(): void
    {
        $g = $this->contractGraph();
        $request = $this->request($g);
        $this->rejects(LogicException::class, fn () => $request->forceFill(['certificate_id' => 999])->save());
        $request->refresh();
        $this->rejects(LogicException::class, fn () => $request->forceFill(['fulfillment_run_id' => null])->save());
        self::assertSame($g['certificate'], $request->fresh()->certificate_id);
        self::assertNotNull($request->fresh()->fulfillment_run_id);
    }
}

/** Shared fixture deliberately replaces only completed appraisal verification, outside P-08 scope. */
trait ContractRequestFixture
{
    protected CaseAccess $access;

    protected ContractRequestAuthorizer $authorizer;

    protected object $results;

    protected static function installContractUsers(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->string('mobile')->nullable();
            $t->timestamp('mobile_verified_at')->nullable();
            $t->timestamp('restricted_at')->nullable();
        });
        DB::table('users')->where('id', 2)->update(['mobile' => '+989123456789', 'mobile_verified_at' => self::TIME]);
        foreach ([3 => 'Official responsible', 4 => 'Ravi signer', 5 => 'Unrelated expert', 6 => 'Supervisor'] as $id => $name) {
            DB::table('users')->insert(['id' => $id, 'name' => $name]);
        }
    }

    protected function setUpContractWork(): void
    {
        $this->authorizer = new ContractRequestAuthorizer;
        $this->access = new CaseAccess($this->authorizer);
        app()->instance(CaseAccess::class, $this->access);
        $this->results = new class
        {
            public bool $blocked = false;

            public function blockedIssuance(CaseFile $case, WorkflowRun $run): bool
            {
                return $this->blocked;
            }

            public function conflicts(WorkflowRun $run): bool
            {
                return false;
            }

            public function assertCertificate(Certificate $certificate, CaseFile $case, WorkflowRun $run): void {}
        };
        app()->instance(ResultService::class, $this->results);
        $handler = new class implements StepHandler
        {
            public function enter(ExecutionContext $context): void {}

            public function validate(ExecutionContext $context, string $action, array $input): void
            {
                ContractWork::validate($context, $action, $input);
            }
        };
        $registry = (new RuntimeRegistry)->registerRuntime(ContractRuntime::CONTRACT)
            ->registerHandler(ContractRuntime::CONTRACT, 'ravi.contract', 1, $handler);
        app()->instance(WorkflowEngine::class, new WorkflowEngine($registry, $this->authorizer));
    }

    protected function contractGraph(): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'contract-test', 'name' => 'Contract test']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published',
            'runtime_contract' => ContractRuntime::CONTRACT, 'policy_snapshot' => json_encode(['entry_step_code' => 'result.choice',
                'contract_manager_id' => 1, 'official_followup_id' => 3, 'supervisor_id' => 6, 'applicant_commands' => true]), 'published_at' => self::TIME]);
        $definitions = [];
        foreach (['result.choice', 'contract.draft', 'contract.customer_review', 'contract.ravi_signature', 'official.requested'] as $code) {
            $official = $code === 'official.requested';
            $definitions[$code] = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => $code,
                'phase_code' => $official ? 'official' : 'contract', 'kind' => 'wait', 'scope' => $official ? 'official_followup' : 'main_service',
                'handler_key' => $official ? 'ravi.official' : 'ravi.contract', 'policy' => json_encode($official ? ['is_primary' => false] : ['applicant_actions' => ['request_auction']])]);
        }
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $definitions['result.choice'],
            'action_key' => 'request_auction', 'target_kind' => 'step', 'to_step_id' => $definitions['contract.draft']]);
        $artwork = $this->insert('appraisal_artworks', ['public_id' => 'contract-artwork', 'category_id' => 1, 'display_title' => 'Painting']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'contract-form']);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['tracking' => 'CONTRACT-CASE', 'user_id' => 2, 'artwork_id' => $artwork, 'category_id' => 1,
            'applicant_form_id' => $formId, 'expert_form_id' => $formId, 'initial_workflow_version_id' => $version, 'supervisor_id' => 6]);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1,
            'title' => 'Painting', 'declared_price_known' => true, 'declared_value_rial' => 100000, 'state' => 'submitted']);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'contract-run']);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId,
            'submission_id' => $submission, 'expert_id' => 5, 'assigned_by' => 6, 'sequence_no' => 1, 'reason' => 'Completed appraisal', 'assigned_at' => self::TIME,
            'state' => 'completed', 'ended_at' => self::TIME]);
        $report = $this->insert('appraisal_report_versions', ['mission_id' => $mission, 'case_id' => $case, 'run_id' => $run, 'form_id' => $formId,
            'author_id' => 5, 'version_no' => 1, 'conclusion' => 'positive', 'authenticity_result' => 'authentic',
            'valuation_rial' => 100000, 'state' => 'signed', 'signed_at' => self::TIME]);
        $certificate = $this->insert('appraisal_certificates', ['case_id' => $case, 'artwork_id' => $artwork, 'version_no' => 1, 'number' => 'CERT-CONTRACT',
            'report_id' => $report, 'result_snapshot' => '{}', 'valuation_rial' => 100000, 'issued_at' => self::TIME, 'issuance_key' => 'cert-contract']);
        $step = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $definitions['result.choice'], 'workflow_version_id' => $version,
            'assigned_to' => 2, 'followup_user_id' => 6, 'waiting_party' => 'applicant', 'entered_at' => self::TIME, 'creation_key' => 'contract-origin']);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run, 'current_submission_id' => $submission, 'current_certificate_id' => $certificate]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $step]);

        return compact('case', 'run', 'step', 'version', 'artwork', 'certificate', 'definitions', 'report', 'mission');
    }

    protected function rejects(string $exception, callable $call): void
    {
        try {
            $call();
            self::fail('Expected '.$exception);
        } catch (\Throwable $error) {
            self::assertInstanceOf($exception, $error, $error->getMessage());
        }
    }
}

final class ContractRequestAuthorizer implements WorkflowAuthorizer
{
    public array $permissions = [
        1 => ['appraisal.cases.view', 'appraisal.contracts.prepare', 'appraisal.contracts.offer', 'appraisal.workflow.advance'],
        2 => [],
        3 => ['appraisal.cases.view', 'appraisal.services.official.followup'],
        4 => ['appraisal.cases.view', 'appraisal.contracts.sign', 'appraisal.workflow.advance'],
        5 => ['appraisal.cases.view', 'appraisal.technical.review', 'appraisal.contracts.prepare'],
        6 => ['appraisal.cases.view', 'appraisal.cases.supervise', 'appraisal.contracts.prepare', 'appraisal.contracts.offer', 'appraisal.workflow.advance'],
    ];

    public function knownAbility(string $ability): bool
    {
        return str_starts_with($ability, 'appraisal.');
    }

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if (! in_array($ability, $this->permissions[$actorId] ?? [], true)) {
            throw new AuthorizationException;
        }
    }
}
