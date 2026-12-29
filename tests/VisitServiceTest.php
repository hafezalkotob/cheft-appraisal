<?php

namespace Cheft\Appraisal\Tests;

use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\VisitQuote;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Operations\ChargeService;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Cheft\Appraisal\Operations\VisitPresenter;
use Cheft\Appraisal\Operations\VisitService;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class VisitServiceTest extends IsolatedDatabaseTestCase
{
    private VisitService $visits;

    private VisitAuthorizer $authorizer;

    private WorkflowEngine $engine;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Schema::table('users', function (Blueprint $t): void {
            $t->string('mobile')->nullable();
            $t->timestamp('mobile_verified_at')->nullable();
            $t->timestamp('restricted_at')->nullable();
        });
        Schema::table('payment_orders', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id');
            $t->string('purpose');
            $t->string('status');
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('total');
            $t->unsignedBigInteger('credit')->default(0);
            $t->unsignedBigInteger('tax')->default(0);
            $t->json('details');
            $t->timestamp('paid_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('payment_attempts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_order_id');
            $t->string('status');
            $t->timestamps();
        });
        DB::table('users')->insert(['id' => 3, 'name' => 'Visit coordinator']);
        DB::table('users')->where('id', 2)->update(['mobile' => '09120000000', 'mobile_verified_at' => self::TIME]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-27 12:00:00');
        Carbon::setTestNow('2026-12-27 12:00:00');
        $this->authorizer = new VisitAuthorizer;
        $access = new CaseAccess($this->authorizer);
        $registry = new RuntimeRegistry;
        (new OperationsRuntime(new IntakeRuntime($access)))->register($registry);
        $this->engine = new WorkflowEngine($registry, $this->authorizer);
        $this->visits = new VisitService($access, $this->engine);
        app()->instance(VisitService::class, $this->visits);
        // This fixture tests visit invariants. Payment gateway and callbacks have their own integration tests.
        app()->instance(ChargeService::class, new class
        {
            public function prepareVisit(int $quoteId, int $actorId, string $key): Charge
            {
                $quote = VisitQuote::findOrFail($quoteId);
                $visit = $quote->visit;
                $run = $visit->run;

                return Charge::create([
                    'case_id' => $run->case_id, 'run_id' => $run->id, 'source_instance_id' => $run->primary_step_instance_id,
                    'visit_quote_id' => $quote->id, 'type' => 'visit', 'payer_id' => $actorId,
                    'amount_rial' => $quote->total_rial, 'tariff_snapshot' => ['quote_id' => $quote->id],
                    'state' => 'pending', 'checkout_key' => hash('sha256', $key),
                ]);
            }
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function graph(): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'visit-test', 'name' => 'Visit test']);
        $policy = ['entry_step_code' => 'technical.documents_review', 'applicant_commands' => true, 'supervisor_id' => 1, 'coordinator_id' => 3,
            'appeal_hours' => 48, 'visit_fee' => ['base_rial' => 100000, 'currency' => 'IRR', 'label' => 'Test tariff', 'version' => 'test-1']];
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published',
            'runtime_contract' => OperationsRuntime::CONTRACT, 'policy_snapshot' => json_encode($policy), 'published_at' => self::TIME]);
        $codes = array_unique(['technical.documents_review', ...array_column(OperationsRuntime::EDGES, 2)]);
        $steps = [];
        foreach ($codes as $code) {
            $actions = match ($code) {
                'visit.method_selection' => ['choose_ravi', 'choose_ravi_held', 'choose_onsite'], 'visit.customer_fee_due' => ['accept_quote', 'accept_included'], default => []
            };
            $steps[$code] = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => $code,
                'phase_code' => 'visit', 'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'ravi.operations',
                'policy' => json_encode(['applicant_actions' => $actions])]);
        }
        foreach (OperationsRuntime::EDGES as [$from, $action, $to]) {
            $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $steps[$from], 'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $steps[$to]]);
        }
        $artwork = $this->insert('appraisal_artworks', ['public_id' => 'visit-test-artwork', 'category_id' => 1, 'display_title' => 'Test painting']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'test-form']);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['tracking' => 'VISIT-CASE', 'user_id' => 2, 'artwork_id' => $artwork, 'category_id' => 1,
            'applicant_form_id' => $formId, 'expert_form_id' => $formId, 'initial_workflow_version_id' => $version, 'supervisor_id' => 1]);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1,
            'title' => 'Painting', 'declared_price_known' => true, 'declared_value_rial' => 100000, 'state' => 'submitted', 'submitted_at' => self::TIME]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'visit-run']);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId,
            'submission_id' => $submission, 'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Technical review', 'assigned_at' => self::TIME]);
        $origin = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $steps['technical.documents_review'], 'workflow_version_id' => $version,
            'mission_id' => $mission, 'assigned_to' => 1, 'followup_user_id' => 1, 'waiting_party' => 'expert', 'entered_at' => self::TIME, 'creation_key' => 'visit-origin']);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run, 'current_submission_id' => $submission]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $origin]);

        return compact('case', 'run', 'mission', 'origin', 'artwork', 'formId', 'submission', 'version');
    }

    private function act(array $g, string $action, array $input = [], int $actor = 1, ?string $key = null): Visit
    {
        $run = WorkflowRun::findOrFail($g['run']);
        $step = $run->primaryStep;

        return $this->visits->act($g['case'], $actor, $action, $input, $run->lock_version, $step->lock_version, $key ?? 'visit:test:'.$action.':'.$run->lock_version);
    }

    private function onsite(array $g, bool $included = false): VisitQuote
    {
        $this->act($g, 'request_visit', ['reason' => 'First physical review']);
        $this->act($g, 'choose_onsite', [], 2);
        $visit = $this->act($g, 'offer_quote', ['base_rial' => 100000, 'adjustments' => $included ? [['amount_rial' => -100000, 'reason' => 'Covered by original service']] : [],
            'billing_kind' => $included ? 'included' : 'payable', 'feasibility_note' => 'Area and access confirmed', 'terms' => 'The agreed test visit conditions'], 3);

        return $visit->quotes()->reorder()->latest('version_no')->firstOrFail();
    }

    private function receipt(array $g): int
    {
        $session = $this->insert('appraisal_custody_sessions', ['artwork_id' => $g['artwork'], 'origin_case_id' => $g['case'], 'received_at' => self::TIME,
            'current_location' => 'Test storage', 'custodian_id' => 3, 'state' => 'held']);
        $this->insert('appraisal_custody_movements', ['custody_session_id' => $session, 'kind' => 'receipt', 'giver_snapshot' => '{}', 'receiver_snapshot' => '{}',
            'receiver_confirmation' => '{}', 'condition_snapshot' => '{}', 'occurred_at' => self::TIME, 'recorded_by' => 3, 'operation_key' => 'test:receipt', 'receipt_no' => 'TEST-IN']);
        DB::table('appraisal_artworks')->where('id', $g['artwork'])->update(['active_custody_session_id' => $session]);

        return $session;
    }

    private function settle(VisitQuote $quote, bool $attempt = true): Charge
    {
        $charge = $quote->charges()->firstOrFail();
        $order = $this->insert('payment_orders', ['user_id' => 2, 'purpose' => 'appraisal_next_charge', 'status' => 'paid', 'subtotal' => $quote->total_rial,
            'total' => $quote->total_rial, 'details' => json_encode(['currency' => 'IRR', 'charge_id' => $charge->id, 'case_id' => $charge->case_id, 'visit_quote_id' => $quote->id, 'service' => 'visit']), 'paid_at' => self::TIME]);
        if ($attempt) {
            $this->insert('payment_attempts', ['payment_order_id' => $order, 'status' => 'paid']);
        }
        $this->insert('appraisal_charge_orders', ['charge_id' => $charge->id, 'payment_order_id' => $order, 'linked_at' => self::TIME]);
        $charge->forceFill(['state' => 'paid', 'settled_order_id' => $order])->save();

        return $charge;
    }

    private function primary(array $g): string
    {
        return WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code;
    }

    public function test_bring_method_waits_for_real_receipt_and_keeps_mission_and_form_pins(): void
    {
        $g = $this->graph();
        $visit = $this->act($g, 'request_visit', ['reason' => 'Check object in person'], 1, 'test:request');
        self::assertSame($visit->id, $this->visits->act($g['case'], 1, 'request_visit', ['reason' => 'Check object in person'], 0, 0, 'test:request')->id);
        $this->act($g, 'choose_ravi', [], 2);
        self::assertSame('custody.awaiting_receipt', $this->primary($g));
        try {
            $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
            self::fail('A planned delivery is not actual custody.');
        } catch (DomainException) {
            self::assertSame('awaiting_receipt', $visit->refresh()->state);
        }
        $session = $this->receipt($g);
        self::assertTrue($this->visits->confirmReceipt($session));
        self::assertSame('custody.awaiting_receipt', $this->primary($g));
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
        self::assertSame('visit.physical_review', $this->primary($g));
        self::assertSame($session, (int) $visit->refresh()->custody_session_id);
        self::assertSame($g['mission'], (int) WorkflowRun::findOrFail($g['run'])->primaryStep->mission_id);
        self::assertSame($g['formId'], (int) $visit->mission->form_id);
        self::assertSame($g['submission'], (int) $visit->mission->submission_id);
    }

    public function test_existing_real_custody_can_be_reused_but_selected_or_empty_session_cannot(): void
    {
        $g = $this->graph();
        $session = $this->receipt($g);
        $this->act($g, 'request_visit', ['reason' => 'A repeat physical review']);
        $visit = $this->act($g, 'choose_ravi', [], 2);
        self::assertSame('visit.scheduling', $this->primary($g));
        self::assertSame($session, (int) $visit->custody_session_id);
        DB::table('appraisal_custody_movements')->where('custody_session_id', $session)->delete();
        $this->expectException(DomainException::class);
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
    }

    public function test_included_offer_requires_owner_acceptance_and_creates_no_payment(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g, true);
        self::assertSame(0, $quote->total_rial);
        self::assertSame('visit.customer_fee_due', $this->primary($g));
        self::assertSame(0, Charge::count());
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        self::assertSame('visit.scheduling', $this->primary($g));
        self::assertSame('ready_to_schedule', $visit->state);
        self::assertSame(0, DB::table('payment_orders')->count());
        self::assertSame(0, Charge::count());
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
        self::assertSame('visit.physical_review', $this->primary($g));
    }

    public function test_payable_quote_requires_genuine_current_payment_before_scheduling(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g);
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        self::assertSame('payment_due', $visit->state);
        self::assertSame('visit.customer_fee_due', $this->primary($g));
        try {
            $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
            self::fail('Acceptance is not payment.');
        } catch (DomainException) {
            self::assertNull($visit->refresh()->scheduled_at);
        }
        $charge = $this->settle($quote);
        self::assertTrue($this->visits->confirmPayment($charge));
        self::assertSame('ready_to_schedule', $visit->refresh()->state);
        self::assertSame('visit.customer_fee_due', $this->primary($g));
        self::assertTrue($this->visits->confirmPayment($charge));
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
        self::assertSame('visit.physical_review', $this->primary($g));
    }

    public function test_paid_label_without_a_paid_gateway_attempt_does_not_satisfy_visit(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g);
        $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        $charge = $this->settle($quote, false);
        self::assertFalse($this->visits->confirmPayment($charge));
        $this->expectException(DomainException::class);
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
    }

    public function test_revised_quote_preserves_old_terms_and_rejects_stale_acceptance(): void
    {
        $g = $this->graph();
        $old = $this->onsite($g);
        $this->act($g, 'revise_quote', ['reason' => 'Customer changed access arrangements'], 3);
        $visit = $this->act($g, 'offer_quote', ['base_rial' => 100000, 'adjustments' => [['amount_rial' => 50000, 'reason' => 'Out of area travel']],
            'billing_kind' => 'payable', 'feasibility_note' => 'New location checked', 'terms' => 'Changed travel conditions'], 3);
        $current = $visit->quotes()->reorder()->latest('version_no')->firstOrFail();
        self::assertSame(2, $current->version_no);
        self::assertSame(150000, $current->total_rial);
        self::assertSame(100000, $old->refresh()->total_rial);
        self::assertSame('The agreed test visit conditions', $old->terms);
        $this->expectException(ValidationException::class);
        $this->act($g, 'accept_quote', ['quote_id' => $old->id], 2);
    }

    public function test_accepted_offer_is_not_rewritten_or_replaced(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g);
        $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        try {
            $this->act($g, 'revise_quote', ['reason' => 'Try to replace accepted terms'], 3);
            self::fail('Accepted terms cannot be replaced.');
        } catch (DomainException) {
            self::assertSame(1, VisitQuote::count());
            self::assertSame(1, Charge::count());
            self::assertNotNull($quote->refresh()->accepted_at);
        }
    }

    public function test_fee_base_adjustment_authority_and_zero_included_total_are_enforced(): void
    {
        $g = $this->graph();
        $this->act($g, 'request_visit', ['reason' => 'First physical review']);
        $this->act($g, 'choose_onsite', [], 2);
        $this->authorizer->denied[] = '3:appraisal.visits.quote.adjust';
        try {
            $this->act($g, 'offer_quote', ['base_rial' => 100000, 'adjustments' => [['amount_rial' => 1, 'reason' => 'Extra']],
                'billing_kind' => 'payable', 'feasibility_note' => 'Confirmed', 'terms' => 'Conditions'], 3);
            self::fail('Adjusting fees needs its separate permission.');
        } catch (AuthorizationException) {
            self::assertSame(0, VisitQuote::count());
        }
        $this->expectException(ValidationException::class);
        $this->act($g, 'offer_quote', ['base_rial' => 100001, 'adjustments' => [], 'billing_kind' => 'payable', 'feasibility_note' => 'Confirmed', 'terms' => 'Conditions'], 3);
    }

    public function test_only_assigned_current_expert_can_request_and_perform_and_evidence_is_required(): void
    {
        $g = $this->graph();
        try {
            $this->act($g, 'request_visit', ['reason' => 'Unauthorized request'], 3);
            self::fail('Unassigned staff must not act for the technical expert.');
        } catch (AuthorizationException) {
            self::assertSame(0, Visit::count());
        }
        $quote = $this->onsite($g, true);
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
        try {
            $this->act($g, 'perform_visit', ['performed_at' => self::TIME, 'evidence_note' => ''], 1);
            self::fail('Performance requires real evidence.');
        } catch (ValidationException) {
            self::assertNull($visit->refresh()->performed_at);
        }
        $this->act($g, 'perform_visit', ['performed_at' => self::TIME, 'evidence_note' => 'Surface and material inspected; measurements recorded'], 1);
        self::assertSame('report.draft', $this->primary($g));
        self::assertSame('performed', $visit->refresh()->state);
        self::assertSame(0, DB::table('appraisal_report_versions')->count());
        self::assertNull($visit->mission->ended_at);
    }

    public function test_holds_pause_and_account_restriction_block_actions_and_do_not_fake_completion(): void
    {
        $g = $this->graph();
        DB::table('users')->where('id', 1)->update(['restricted_at' => self::TIME]);
        try {
            $this->act($g, 'request_visit', ['reason' => 'Try restricted account']);
            self::fail('Even permissive authorizers cannot bypass account restriction.');
        } catch (AuthorizationException) {
            self::assertSame(0, Visit::count());
        }
        DB::table('users')->where('id', 1)->update(['restricted_at' => null]);
        $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'withdrawal', 'scope' => 'main_service', 'reason' => 'Pending decision', 'opened_at' => self::TIME]);
        $this->expectException(DomainException::class);
        $this->act($g, 'request_visit', ['reason' => 'Must stay blocked']);
    }

    public function test_stale_versions_and_reused_keys_do_not_create_more_visits(): void
    {
        $g = $this->graph();
        $this->act($g, 'request_visit', ['reason' => 'First request'], 1, 'visit:one');
        try {
            $this->visits->act($g['case'], 2, 'choose_ravi', [], 0, 0, 'visit:stale');
            self::fail('A stale form must not select a method.');
        } catch (ValidationException) {
            self::assertSame('visit.method_selection', $this->primary($g));
        }
        $this->expectException(DomainException::class);
        $this->act($g, 'request_visit', ['reason' => 'Different request'], 1, 'visit:one');
    }

    public function test_late_payment_and_receipt_never_reopen_closed_main_run(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g);
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        $charge = $this->settle($quote);
        $primary = WorkflowRun::findOrFail($g['run'])->primary_step_instance_id;
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => self::TIME]);
        self::assertFalse($this->visits->confirmPayment($charge));
        self::assertSame('payment_due', $visit->refresh()->state);
        self::assertSame('closed', WorkflowRun::findOrFail($g['run'])->lifecycle);
        self::assertSame($primary, WorkflowRun::findOrFail($g['run'])->primary_step_instance_id);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['primary_step_instance_id' => null]);
        $historical = (new VisitPresenter(new CaseAccess($this->authorizer)))->view(CaseFile::findOrFail($g['case']), 2);
        self::assertSame($quote->id, $historical['quote']['id']);
        self::assertSame([], $historical['actions']);
        $session = $this->receipt($g);
        self::assertFalse($this->visits->confirmReceipt($session));
        self::assertSame('closed', WorkflowRun::findOrFail($g['run'])->lifecycle);
    }

    public function test_settlement_during_hold_or_pause_stays_financially_true_without_advancing_service(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g);
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        $charge = $this->settle($quote);
        $hold = $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'withdrawal', 'scope' => 'main_service', 'reason' => 'Pending decision', 'opened_at' => self::TIME]);
        self::assertFalse($this->visits->confirmPayment($charge));
        self::assertSame('paid', $charge->refresh()->state);
        self::assertSame('payment_due', $visit->refresh()->state);
        DB::table('appraisal_holds')->where('id', $hold)->update(['released_at' => self::TIME, 'released_by' => 1]);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'paused']);
        self::assertFalse($this->visits->confirmPayment($charge));
        try {
            $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
            self::fail('Paused work must not schedule.');
        } catch (DomainException) {
            self::assertNull($visit->refresh()->scheduled_at);
        }
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'active']);
        self::assertTrue($this->visits->confirmPayment($charge));
        self::assertSame('ready_to_schedule', $visit->refresh()->state);
        self::assertSame('visit.customer_fee_due', $this->primary($g));
    }

    public function test_receipt_without_same_artwork_or_after_physical_return_cannot_enable_internal_visit(): void
    {
        $g = $this->graph();
        $this->act($g, 'request_visit', ['reason' => 'Inspect after receipt']);
        $visit = $this->act($g, 'choose_ravi', [], 2);
        $session = $this->receipt($g);
        $another = $this->insert('appraisal_artworks', ['public_id' => 'another-artwork', 'category_id' => 1, 'display_title' => 'Different painting']);
        DB::table('appraisal_custody_sessions')->where('id', $session)->update(['artwork_id' => $another]);
        self::assertFalse($this->visits->confirmReceipt($session));
        self::assertNull($visit->refresh()->custody_session_id);
        DB::table('appraisal_custody_sessions')->where('id', $session)->update(['artwork_id' => $g['artwork']]);
        self::assertTrue($this->visits->confirmReceipt($session));
        DB::table('appraisal_custody_sessions')->where('id', $session)->update(['state' => 'returned', 'closed_at' => self::TIME]);
        $this->expectException(DomainException::class);
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
    }

    public function test_revoked_expert_permission_prevents_new_scheduling_while_preserving_pins(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g, true);
        $visit = $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        $this->authorizer->denied[] = '1:appraisal.technical.review';
        try {
            $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
            self::fail('Scheduling needs a current authorized technical expert.');
        } catch (DomainException) {
            self::assertSame($g['mission'], (int) $visit->mission_id);
            self::assertSame($g['formId'], (int) $visit->mission->form_id);
            self::assertNull($visit->refresh()->scheduled_at);
        }
    }

    public function test_direct_workflow_advance_without_matching_domain_decision_is_rejected(): void
    {
        $g = $this->graph();
        $visit = $this->act($g, 'request_visit', ['reason' => 'Actual request']);
        $run = WorkflowRun::findOrFail($g['run']);
        $step = $run->primaryStep;
        $this->expectException(DomainException::class);
        $this->visits->validateTransition(new ExecutionContext(CaseFile::findOrFail($g['case']), $run, $step, 2), 'choose_ravi', ['visit_id' => $visit->id, 'decision_id' => Decision::first()->id, 'quote_id' => null]);
    }

    public function test_presenter_keeps_coordinator_scope_during_customer_wait_and_emits_only_explicit_data(): void
    {
        $g = $this->graph();
        $this->authorizer->denied[] = '3:appraisal.cases.supervise';
        $presenter = new VisitPresenter(new CaseAccess($this->authorizer));
        $this->act($g, 'request_visit', ['reason' => 'Direct review required']);
        $data = $presenter->view(CaseFile::findOrFail($g['case']), 2);
        self::assertSame(['choose_ravi', 'choose_onsite'], $data['actions']);
        $this->act($g, 'choose_onsite', [], 2);
        $data = $presenter->view(CaseFile::findOrFail($g['case']), 3);
        self::assertSame(['offer_quote'], $data['actions']);
        $visit = $this->act($g, 'offer_quote', ['base_rial' => 100000, 'adjustments' => [], 'billing_kind' => 'payable', 'feasibility_note' => 'Access confirmed', 'terms' => 'Current version terms'], 3);
        $data = $presenter->view(CaseFile::findOrFail($g['case']), 3);
        self::assertSame(['revise_quote'], $data['actions']);
        self::assertSame($visit->id, $data['id']);
        self::assertSame('Current version terms', $data['quote']['terms']);
        self::assertArrayNotHasKey('created_by', $data['quote']);
        self::assertStringNotContainsString('Test applicant', json_encode($data));
        $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'information', 'scope' => 'main_service', 'reason' => 'Need evidence', 'opened_at' => self::TIME]);
        self::assertSame([], $presenter->view(CaseFile::findOrFail($g['case']), 2)['actions']);
    }

    public function test_offered_quote_content_and_recorded_acceptance_cannot_be_edited_by_later_model_writers(): void
    {
        $g = $this->graph();
        $quote = $this->onsite($g, true);
        try {
            $quote->forceFill(['terms' => 'Changed after offer'])->save();
            self::fail('Offered terms must be immutable.');
        } catch (DomainException) {
            self::assertSame('The agreed test visit conditions', $quote->refresh()->terms);
        }
        $this->act($g, 'accept_quote', ['quote_id' => $quote->id], 2);
        try {
            $quote->refresh()->forceFill(['accepted_by' => 1])->save();
            self::fail('Accepted identity must be immutable.');
        } catch (DomainException) {
            self::assertSame(2, (int) $quote->refresh()->accepted_by);
        }
        $this->expectException(DomainException::class);
        $quote->delete();
    }

    public function test_actual_receipt_during_hold_becomes_schedulable_after_hold_release_without_read_side_mutation(): void
    {
        $g = $this->graph();
        $this->act($g, 'request_visit', ['reason' => 'Inspect after actual receipt']);
        $visit = $this->act($g, 'choose_ravi', [], 2);
        $presenter = new VisitPresenter(new CaseAccess($this->authorizer));
        $hold = $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'withdrawal', 'scope' => 'main_service', 'reason' => 'Review withdrawal', 'opened_at' => self::TIME]);
        $session = $this->receipt($g);
        self::assertFalse($this->visits->confirmReceipt($session));
        $during = $presenter->view(CaseFile::findOrFail($g['case']), 3);
        self::assertFalse($during['ready_to_schedule']);
        self::assertSame([], $during['actions']);
        DB::table('appraisal_holds')->where('id', $hold)->update(['released_at' => self::TIME, 'released_by' => 1]);
        $runBefore = WorkflowRun::findOrFail($g['run']);
        $after = $presenter->view(CaseFile::findOrFail($g['case']), 3);
        self::assertTrue($after['ready_to_schedule']);
        self::assertContains('schedule_visit', $after['actions']);
        self::assertTrue($presenter->view(CaseFile::findOrFail($g['case']), 2)['ready_to_schedule']);
        self::assertSame('awaiting_receipt', $visit->refresh()->state);
        self::assertNull($visit->custody_session_id);
        self::assertSame($runBefore->lock_version, WorkflowRun::findOrFail($g['run'])->lock_version);
        self::assertSame('custody.awaiting_receipt', $this->primary($g));
        $this->act($g, 'schedule_visit', ['scheduled_at' => '2026-12-28 12:00:00'], 3);
        self::assertSame('visit.physical_review', $this->primary($g));
        self::assertSame($session, (int) $visit->refresh()->custody_session_id);
    }
}

final class VisitAuthorizer implements WorkflowAuthorizer
{
    public array $denied = [];

    public function knownAbility(string $ability): bool
    {
        return str_starts_with($ability, 'appraisal.');
    }

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if (in_array($actorId.':'.$ability, $this->denied, true)) {
            throw new AuthorizationException;
        }
    }
}
