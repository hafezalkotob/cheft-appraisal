<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\PaymentOrder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\NotificationIntent;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\ChargeService;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Operations\VisitService;
use Cheft\Appraisal\Operations\WithdrawalService;
use Cheft\Appraisal\Persistence\Schema\OperationsSchema;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class OperationsFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $applicant;

    private CategoryRecord $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now(), 'name' => 'Private Owner']);
        $this->category = CategoryRecord::create(['name' => 'Painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'painting', [$this->category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $this->publish();
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function publish(): void
    {
        $version = app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test-1'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Onsite', 'version' => 'test-1']);
        app(DefinitionPublisher::class)->publishWorkflow($version->id, $this->manager->id, true);
    }

    private function submit(bool $known = true): CaseFile
    {
        $service = app(CaseService::class);
        $case = $service->create($this->applicant->id, $this->category->id, $this->key());
        $case = $service->saveDraft($case->id, $this->applicant->id, 0, $this->key(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Artwork', 'capacity' => 'owner', 'declared_price_known' => $known,
            'declared_value_rial' => $known ? 1000000 : null, 'answers' => ['width' => 50]]);

        return $service->submit($case->id, $this->applicant->id, $case->lock_version, $this->key());
    }

    private function technical(): CaseFile
    {
        $case = $this->submit();
        app(CaseService::class)->qualify($this->category->id, $this->manager->id, $this->manager->id, true);
        foreach (['ready_intake', 'assign_intake', 'approve', 'assign_technical'] as $action) {
            $case->refresh();
            $run = $case->mainRun;
            $step = $run->primaryStep;
            $case = app(CaseService::class)->act($case->id, $this->manager->id, $action,
                str_starts_with($action, 'assign') ? ['assignee_id' => $this->manager->id, 'reason' => 'Assigned for testing'] : [], $run->lock_version, $step->lock_version, $this->key());
        }

        return $case;
    }

    private function visit(CaseFile $case, string $action, array $input = [], bool $owner = false)
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(VisitService::class)->act($case->id, $owner ? $this->applicant->id : $this->manager->id, $action, $input, $run->lock_version, $step->lock_version, $this->key());
    }

    public function test_operations_definition_and_known_price_submission_render_real_registered_paths(): void
    {
        $case = $this->submit();
        self::assertSame('ravi.operations.v1', $case->mainRun->definition->runtime_contract);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('appraisal::operations.');
        self::assertSame(0, Charge::count());
    }

    public function test_unknown_price_creates_one_pinned_charge_without_a_workflow_run(): void
    {
        $case = $this->submit(false);
        $charge = Charge::where('case_id', $case->id)->firstOrFail();
        self::assertNull($charge->run_id);
        self::assertNull($case->main_run_id);
        self::assertSame(100000, $charge->amount_rial);
        self::assertSame('prepared', $case->currentSubmission->state);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk();
        $this->publish();
        self::assertSame($case->initial_workflow_version_id, $charge->tariff_snapshot['workflow_version_id']);
    }

    public function test_operations_rollback_refuses_pre_submission_financial_history(): void
    {
        $case = $this->submit(false);
        try {
            OperationsSchema::rollback();
            self::fail('Rollback must retain pre-submission charges.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Pre-submission charges', $exception->getMessage());
        }
        self::assertSame(1, $case->charges()->count());
        self::assertNull($case->charges()->firstOrFail()->run_id);
    }

    public function test_pre_submission_financial_issue_remains_visible_to_authorized_supervision_after_reviewer_restriction(): void
    {
        $finance = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $version = app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $finance->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => 'test']);
        app(DefinitionPublisher::class)->publishWorkflow($version->id, $this->manager->id, true);
        $case = $this->submit(false);
        $order = $this->settledOrder($case->charges()->firstOrFail());
        $order->update(['total' => $order->total + 1]);
        $finance->forceFill(['restricted_at' => now()])->save();
        app(ChargeService::class)->fulfill($order);
        self::assertNull($case->fresh()->main_run_id);
        self::assertTrue(app(CaseAccess::class)->canView($this->manager->id, $case));
        self::assertFalse(app(CaseAccess::class)->isAllowed($finance->id, 'appraisal.financial.reconcile', $case));
        $this->actingAs($this->manager)->get(route('appraisal.intake.index', ['step' => 'financial.reconciliation']))->assertOk()->assertSee($case->tracking);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee(__('appraisal::payments-next.review'));
    }

    public function test_operations_setup_rejects_coordinator_without_workflow_permission(): void
    {
        $role = Role::forceCreate(['name' => 'coordinator-without-advance', 'title' => 'Coordinator']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.visits.coordinate'])->pluck('id'));
        $coordinator = $this->makeUser($role->name, ['mobile_verified_at' => now()]);
        $this->expectException(ValidationException::class);
        app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $coordinator->id, $this->manager->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => 'test']);
    }

    public function test_withdrawal_decline_preserves_origin_assignment_other_holds_and_paused_lifecycle(): void
    {
        $case = $this->technical();
        $run = $case->mainRun;
        $origin = $run->primaryStep;
        $other = app(WorkflowEngine::class)->openHold($run->id, $this->manager->id, $run->lock_version, $this->key(), 'manual', 'main_service', 'Other open issue');
        $run = app(WorkflowEngine::class)->pause($run->id, $this->manager->id, $run->fresh()->lock_version, $this->key(), 'Follow-up recorded');
        $request = app(WithdrawalService::class)->request($case->id, $this->applicant->id, $run->lock_version, $this->key(), 'No longer continuing');
        app(WithdrawalService::class)->review($request->id, $this->manager->id, $run->fresh()->lock_version, $this->key(), false, 'Applicant asked to continue');
        self::assertSame('paused', $run->fresh()->lifecycle);
        self::assertEquals($origin->id, $run->fresh()->primary_step_instance_id);
        self::assertNull($other->fresh()->released_at);
        self::assertEquals($origin->assigned_to, $origin->fresh()->assigned_to);
    }

    private function settledOrder(Charge $charge): PaymentOrder
    {
        $details = ['title' => $charge->tariff_snapshot['label'], 'case_id' => (int) $charge->case_id, 'charge_id' => (int) $charge->id,
            'service' => $charge->type, 'submission_id' => $charge->submission_id ? (int) $charge->submission_id : null,
            'visit_quote_id' => $charge->visit_quote_id ? (int) $charge->visit_quote_id : null, 'currency' => 'IRR',
            'tariff_digest' => Operations::fingerprint($charge->tariff_snapshot)];
        $order = PaymentOrder::create(['user_id' => $this->applicant->id, 'public_id' => $this->key(), 'checkout_key' => $charge->checkout_key,
            'purpose' => AppraisalChargePurpose::PURPOSE, 'status' => 'paid', 'paid_at' => now(), 'display_unit' => 'rial',
            'subtotal' => $charge->amount_rial, 'total' => $charge->amount_rial, 'credit' => 0, 'tax' => 0, 'tax_rate' => 0, 'details' => $details]);
        $order->attempts()->create(['public_id' => $this->key(), 'provider' => 'fixture', 'status' => 'paid', 'credentials' => [], 'reference' => 'TEST-'.$order->id]);
        ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $order->id, 'linked_at' => now()]);

        return $order;
    }

    public function test_simulated_verified_initial_settlement_starts_original_version_once(): void
    {
        $case = $this->submit(false);
        $charge = $case->charges()->firstOrFail();
        $original = $case->initial_workflow_version_id;
        $this->publish();
        $order = $this->settledOrder($charge);
        foreach ([1, 2] as $attempt) {
            app(ChargeService::class)->fulfill($order);
        }
        $case->refresh();
        self::assertSame('submitted', $case->currentSubmission->state);
        self::assertEquals($original, $case->mainRun->workflow_version_id);
        self::assertSame('supervision.review', $case->mainRun->primaryStep->definition->code);
        self::assertSame(1, $case->runs()->where('kind', 'main')->count());
        self::assertSame('settled', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
    }

    public function test_late_visit_payment_after_withdrawal_keeps_money_and_independent_financial_work(): void
    {
        $case = $this->technical();
        $this->visit($case, 'request_visit', ['reason' => 'Examination']);
        $this->visit($case, 'choose_onsite', [], true);
        $visit = $this->visit($case, 'offer_quote', ['feasibility_note' => 'Checked', 'base_rial' => 200000, 'adjustments' => [], 'billing_kind' => 'payable', 'terms' => 'Visit terms']);
        $quote = $visit->quotes()->firstOrFail();
        $this->visit($case, 'accept_quote', ['quote_id' => $quote->id], true);
        $case->refresh();
        $charge = $case->charges()->where('type', 'visit')->firstOrFail();
        $run = $case->mainRun;
        $request = app(WithdrawalService::class)->request($case->id, $this->applicant->id, $run->lock_version, $this->key(), 'Stop this service');
        app(WithdrawalService::class)->review($request->id, $this->manager->id, $run->fresh()->lock_version, $this->key(), true, 'Confirmed', 'Gateway outcome will be reviewed independently', 'No artwork received');
        $order = $this->settledOrder($charge->fresh());
        app(ChargeService::class)->fulfill($order);
        self::assertSame('paid', $order->fresh()->status);
        self::assertSame('withdrawn', $run->fresh()->closure_reason);
        self::assertNull($run->fresh()->primary_step_instance_id);
        self::assertSame('late_payment', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame(1, $case->runs()->where('kind', 'followup')->where('lifecycle', 'active')->count());
        $this->actingAs($this->manager)->get(route('appraisal.intake.index', ['step' => 'financial.reconciliation']))->assertOk()->assertSee($case->tracking);
    }

    public function test_withdrawal_http_requires_explicit_finance_and_custody_disposition_and_closes_once(): void
    {
        $case = $this->technical();
        $run = $case->mainRun;
        $this->actingAs($this->applicant)->post(route('appraisal.operations.withdrawal.request', $case->id), ['run_version' => $run->lock_version, 'operation_key' => $this->key(), 'reason' => 'Requested by owner'])->assertSessionHasNoErrors();
        $request = DB::table('appraisal_action_requests')->where('type', 'withdrawal')->first();
        $payload = ['run_version' => $run->fresh()->lock_version, 'operation_key' => $this->key(), 'accept' => 1, 'reason' => 'Confirmed'];
        $this->actingAs($this->manager)->post(route('appraisal.operations.withdrawal.review', ['case' => $case->id, 'withdrawal' => $request->id]), $payload)->assertSessionHasErrors(['financial_plan', 'custody_plan']);
        $payload += ['financial_plan' => 'No charges paid or open', 'custody_plan' => 'No artifact received'];
        foreach ([1, 2] as $attempt) {
            $this->post(route('appraisal.operations.withdrawal.review', ['case' => $case->id, 'withdrawal' => $request->id]), $payload)->assertSessionHasNoErrors();
        }
        self::assertSame('withdrawn', $run->fresh()->closure_reason);
        self::assertNull($run->fresh()->primary_step_instance_id);
        self::assertSame('cancelled', ReviewMission::where('run_id', $run->id)->firstOrFail()->state);
        $this->actingAs($this->applicant)->post(route('appraisal.operations.withdrawal.request', $case->id), ['run_version' => $run->fresh()->lock_version, 'operation_key' => $this->key(), 'reason' => 'Repeat'])->assertSessionHasErrors('action');
    }

    public function test_visit_included_quote_requires_owner_acceptance_and_reaches_report_boundary(): void
    {
        $case = $this->technical();
        $this->visit($case, 'request_visit', ['reason' => 'Physical evidence needed']);
        $this->visit($case, 'choose_onsite', [], true);
        $visit = $this->visit($case, 'offer_quote', ['feasibility_note' => 'Service area checked', 'base_rial' => 200000, 'adjustments' => [['amount_rial' => -200000, 'reason' => 'Included existing service']], 'billing_kind' => 'included', 'terms' => 'No additional payment required']);
        $quote = $visit->quotes()->reorder()->latest('version_no')->firstOrFail();
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('No additional payment required');
        $this->visit($case, 'accept_quote', ['quote_id' => $quote->id], true);
        self::assertSame(0, Charge::where('case_id', $case->id)->count());
        $this->visit($case, 'schedule_visit', ['scheduled_at' => now()->addHour()->toIso8601String()]);
        $this->travel(2)->hours();
        $this->visit($case, 'perform_visit', ['performed_at' => now()->subMinute()->toIso8601String(), 'evidence_note' => 'Examined dimensions, materials and condition']);
        self::assertSame('report.draft', $case->fresh()->mainRun->primaryStep->definition->code);
        $this->travelBack();
    }

    public function test_withdrawal_cancels_only_unsent_reminders_of_cancelled_service_work(): void
    {
        $case = $this->technical();
        $run = $case->mainRun;
        $origin = $run->primaryStep;
        $definition = WorkflowStep::where('workflow_version_id', $run->workflow_version_id)->where('code', 'custody.discrepancy_review')->firstOrFail();
        $side = StepInstance::create(['run_id' => $run->id, 'workflow_version_id' => $run->workflow_version_id,
            'step_definition_id' => $definition->id, 'origin_instance_id' => $origin->id, 'assigned_to' => $this->manager->id,
            'followup_user_id' => $this->manager->id, 'waiting_party' => 'staff', 'entered_at' => now(), 'creation_key' => 'preserved-reminder-work']);
        $sms = DB::table('sms_logs')->insertGetId(['operation_key' => 'reminder-log', 'channel' => 'fixture', 'module' => 'appraisal', 'mobile' => '09000000000', 'status' => 'queued']);
        $make = function (int $stepId, ?int $log = null) use ($case, $run) {
            $key = $this->key();

            return NotificationIntent::create(['case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $stepId,
                'event_id' => $case->history()->firstOrFail()->id, 'rule_key' => 'reminder.test', 'rule_version' => 1, 'recipient_user_id' => $this->manager->id,
                'recipient_snapshot' => [], 'template_values' => [], 'channel' => 'fixture', 'occurrence_key' => $key, 'available_at' => now(),
                'operation_key' => $key, 'state' => 'pending', 'sms_log_id' => $log]);
        };
        $ordinary = $make($origin->id);
        $independent = $make($side->id);
        $allocated = $make($origin->id, $sms);
        $request = app(WithdrawalService::class)->request($case->id, $this->applicant->id, $run->lock_version, $this->key(), 'Withdraw');
        app(WithdrawalService::class)->review($request->id, $this->manager->id, $run->fresh()->lock_version, $this->key(), true, 'Confirmed', 'No open fee', 'Assigned custodian retains any independent work');
        self::assertSame('cancelled', $ordinary->fresh()->state);
        self::assertSame('pending', $independent->fresh()->state);
        self::assertSame('pending', $allocated->fresh()->state);
        self::assertSame('ready', $side->fresh()->state);
        self::assertSame('queued', DB::table('sms_logs')->where('id', $sms)->value('status'));
    }

    public function test_quote_content_and_acceptance_cannot_be_rewritten(): void
    {
        $case = $this->technical();
        $this->visit($case, 'request_visit', ['reason' => 'Examination']);
        $this->visit($case, 'choose_onsite', [], true);
        $visit = $this->visit($case, 'offer_quote', ['feasibility_note' => 'Checked', 'base_rial' => 200000, 'adjustments' => [], 'billing_kind' => 'payable', 'terms' => 'Quoted immutable terms']);
        $quote = $visit->quotes()->firstOrFail();
        $this->expectException(DomainException::class);
        $quote->update(['terms' => 'Changed after offer']);
    }
}
