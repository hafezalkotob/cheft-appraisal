<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\PaymentAttempt;
use App\Models\PaymentOrder;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\ChargeService;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class ChargePaymentFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $applicant;

    private CaseFile $case;

    private Charge $charge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $category = CategoryRecord::create(['name' => 'Payment painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'payment_form', [$category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $version = app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 50000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test-1'],
            ['base_rial' => 100000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => 'test-1']);
        $publisher->publishWorkflow($version->id, $this->manager->id, true);
        $cases = app(CaseService::class);
        $case = $cases->create($this->applicant->id, $category->id, (string) Str::uuid());
        $case = $cases->saveDraft($case->id, $this->applicant->id, 0, (string) Str::uuid(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Payment artwork', 'capacity' => 'owner',
            'declared_price_known' => false, 'answers' => ['width' => 40]]);
        $this->case = $cases->submit($case->id, $this->applicant->id, $case->lock_version, (string) Str::uuid());
        $this->charge = Charge::where('case_id', $case->id)->firstOrFail();
        $this->actingAs($this->applicant);
    }

    private function order(string $status = 'pending'): PaymentOrder
    {
        $charge = $this->charge;
        $order = PaymentOrder::factory()->create(['purpose' => AppraisalChargePurpose::PURPOSE, 'user_id' => $this->applicant->id,
            'checkout_key' => $charge->checkout_key, 'status' => $status, 'paid_at' => $status === 'paid' ? now() : null,
            'subtotal' => $charge->amount_rial, 'total' => $charge->amount_rial, 'tax' => 0, 'credit' => 0, 'tax_rate' => 0,
            'details' => ['title' => $charge->tariff_snapshot['label'], 'case_id' => (int) $charge->case_id, 'charge_id' => (int) $charge->id,
                'service' => 'appraisal', 'submission_id' => (int) $charge->submission_id, 'visit_quote_id' => null, 'currency' => 'IRR',
                'tariff_digest' => Operations::fingerprint($charge->tariff_snapshot)],
        ]);
        ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $order->id, 'linked_at' => now(), 'reconciliation_state' => 'linked']);
        PaymentAttempt::factory()->create(['payment_order_id' => $order->id, 'status' => $status, 'reference' => 'fixture-only',
            'redirect_url' => $status === 'pending' ? 'https://payments.invalid/current' : null]);

        return $order;
    }

    public function test_owner_sees_explicit_rial_fee_and_other_users_cannot_access_payment_pages(): void
    {
        $this->get(route('appraisal.operations.payment.show', $this->charge->id))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('50,000')->assertSee(__('appraisal::payments-next.fee_explanation'))->assertDontSee('appraisal::payments-next');
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(route('appraisal.operations.payment.show', $this->charge->id), false);
        $order = $this->order();
        $this->actingAs($this->manager);
        $this->get(route('appraisal.operations.payment.show', $this->charge->id))->assertNotFound();
        $this->get(route('appraisal.operations.payment.result', $order->public_id))->assertNotFound();
        $this->post(route('appraisal.operations.payment.check', $order->public_id))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_continue_uses_only_saved_current_attempt_and_rejects_cancelled_service(): void
    {
        $order = $this->order();
        $this->get(route('appraisal.operations.payment.continue', $order->public_id))->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('https://payments.invalid/current', false)
            ->assertDontSee('fixture-only', false);
        $order->latestAttempt->update(['redirect_url' => 'javascript:alert(1)']);
        $this->get(route('appraisal.operations.payment.continue', $order->public_id))->assertStatus(409);
        $order->latestAttempt->update(['redirect_url' => 'https://payments.invalid/current']);
        $this->charge->forceFill(['state' => 'cancelled'])->save();
        $this->get(route('appraisal.operations.payment.continue', $order->public_id))->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_result_rejects_cross_case_source_and_hides_internal_financial_details(): void
    {
        $order = $this->order('paid');
        $this->get(route('appraisal.operations.payment.result', $order->public_id))->assertOk()->assertSee($order->orderNumber())
            ->assertDontSee('tariff_digest')->assertDontSee($this->charge->checkout_key)->assertDontSee('appraisal::payments-next');
        $details = $order->details;
        $details['case_id'] = $this->case->id + 1;
        $order->update(['details' => $details]);
        $this->get(route('appraisal.operations.payment.result', $order->public_id))->assertNotFound();
        $this->get(route('appraisal.operations.payment.continue', $order->public_id))->assertNotFound();
    }

    public function test_confirmed_fee_starts_original_pinned_workflow_and_preserves_known_financial_values(): void
    {
        $order = $this->order('paid');
        app(ChargeService::class)->fulfill($order);
        self::assertSame('submitted', $this->case->refresh()->currentSubmission->state);
        self::assertSame($this->case->initial_workflow_version_id, $this->case->mainRun->workflow_version_id);
        self::assertSame('supervision.review', $this->case->mainRun->primaryStep->definition->code);
        $this->get(route('appraisal.operations.payment.result', $order->public_id))->assertOk()->assertSee(__('appraisal::payments-next.order_statuses.paid'));
        self::assertSame(50000, $order->fresh()->total);
    }

    public function test_refund_review_preserves_an_assigned_visible_obligation_and_cannot_reopen_case(): void
    {
        $order = $this->order('paid');
        $this->charge->forceFill(['state' => 'cancelled'])->save();
        app(ChargeService::class)->fulfill($order);
        $review = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail();
        $this->actingAs($this->manager);
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(__('appraisal::payments-next.review'));
        $this->post(route('appraisal.operations.financial.review', ['case' => $this->case->id, 'order' => $order->id]), [
            'run_version' => $review->lock_version, 'operation_key' => (string) Str::uuid(), 'disposition' => 'refund_required', 'reason' => 'Service cancelled before work began.',
        ])->assertRedirect(route('appraisal.intake.show', $this->case->id))->assertSessionHasNoErrors();
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(__('appraisal::payments-next.refund_pending'));
        self::assertSame('active', $review->fresh()->lifecycle);
        self::assertSame('waiting', $review->fresh()->primaryStep->state);
        self::assertSame('refund_pending', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertNull($this->case->refresh()->main_run_id);
        self::assertSame('paid', $order->fresh()->status);
        self::assertSame($this->manager->id, (int) $review->fresh()->primaryStep->assigned_to);
        self::assertSame(0, DB::table('appraisal_signatures')->count());
    }
}
