<?php

namespace Cheft\Appraisal\Tests;

use App\Models\PaymentAttempt;
use App\Models\PaymentOrder;
use App\Models\PaymentProvider;
use App\Payments\ClubPurchases;
use App\Payments\GatewayResult;
use App\Payments\PaymentCheckout;
use App\Payments\PaymentGateway;
use App\Payments\PaymentGatewayRegistry;
use App\Payments\PaymentPurposeRegistry;
use App\Payments\PaymentSettings;
use App\Support\SettingsStore;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\ChargeService;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class ChargeServiceTest extends IsolatedDatabaseTestCase
{
    private ChargeService $charges;

    private ChargeAuthorizer $authorizer;

    private object $consumer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Financial fixtures require isolated in-memory SQLite.');
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('restricted_at')->nullable();
            $table->string('mobile')->nullable();
        });
        Schema::table('payment_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->string('public_id')->unique();
            $table->string('checkout_key');
            $table->string('purpose');
            $table->string('status');
            $table->string('display_unit')->default('IRR');
            foreach (['subtotal', 'credit', 'tax_rate', 'tax', 'total'] as $column) {
                $table->unsignedBigInteger($column)->default(0);
            }
            $table->json('details');
            $table->timestamp('paid_at')->nullable();
            $table->string('admin_resolution')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['user_id', 'checkout_key']);
        });
        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payment_order_id');
            $table->string('public_id');
            $table->string('provider')->default('fixture');
            $table->string('status');
            foreach (['provider_status', 'reference', 'tracking', 'redirect_url', 'credentials'] as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamp('next_check_at')->nullable();
            $table->timestamps();
        });
        Schema::create('payment_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->boolean('enabled');
            $table->text('credentials');
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = new ChargeAuthorizer;
        $this->charges = new ChargeService(new CaseAccess($this->authorizer));
        $this->consumer = new class
        {
            public bool $accept = true;

            public int $calls = 0;

            public function finalizePaidSubmission(Charge $charge): bool
            {
                $this->calls++;

                return $this->accept;
            }
        };
        Container::getInstance()->instance(CaseService::class, $this->consumer);
    }

    private function graph(?array $tariff = null): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'charge-'.bin2hex(random_bytes(6)), 'name' => 'Charges']);
        $version = $this->insert('appraisal_workflow_versions', [
            'workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.operations.v1', 'published_at' => self::TIME,
            'policy_snapshot' => json_encode(['financial_reviewer_id' => 1, 'appraisal_fee' => $tariff ?? ['amount_rial' => 450000, 'currency' => 'IRR', 'label' => 'Appraisal fee', 'version' => 'tariff-2026']], JSON_THROW_ON_ERROR),
        ]);
        $definition = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'financial.reconciliation', 'phase_code' => 'financial',
            'kind' => 'human', 'scope' => 'financial_reconciliation', 'handler_key' => 'ravi.financial', 'handler_version' => '1', 'policy' => '{"is_primary":false}']);
        $form = $this->insert('appraisal_forms', ['scope' => 'applicant', 'code' => 'applicant-'.bin2hex(random_bytes(6))]);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'CHARGE-'.bin2hex(random_bytes(6)), 'supervisor_id' => 1,
            'applicant_form_id' => $formId, 'initial_workflow_version_id' => $version]);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1,
            'title' => 'Painting', 'declared_price_known' => false, 'state' => 'prepared', 'prepared_at' => self::TIME]);
        DB::table('appraisal_cases')->where('id', $case)->update(['current_submission_id' => $submission]);

        return compact('case', 'submission', 'version', 'definition');
    }

    private function prepare(array $graph): Charge
    {
        return $this->charges->prepareAppraisal($graph['case'], 2, 0, 'charge:prepare:'.$graph['case']);
    }

    private function order(Charge $charge, bool $link = true, array $changes = [], bool $verified = true): PaymentOrder
    {
        $order = PaymentOrder::create(array_replace([
            'user_id' => $charge->payer_id, 'public_id' => (string) Str::uuid(), 'checkout_key' => $charge->checkout_key,
            'purpose' => AppraisalChargePurpose::PURPOSE, 'status' => 'paid', 'paid_at' => self::TIME, 'subtotal' => $charge->amount_rial,
            'total' => $charge->amount_rial, 'credit' => 0, 'tax' => 0, 'tax_rate' => 0,
            'details' => ['title' => $charge->tariff_snapshot['label'], 'case_id' => (int) $charge->case_id, 'charge_id' => (int) $charge->id,
                'service' => 'appraisal', 'submission_id' => (int) $charge->submission_id, 'visit_quote_id' => null, 'currency' => 'IRR',
                'tariff_digest' => Operations::fingerprint($charge->tariff_snapshot)],
        ], $changes));
        if ($link) {
            ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $order->id, 'linked_at' => now(), 'reconciliation_state' => 'linked']);
        }
        if ($verified) {
            PaymentAttempt::create(['payment_order_id' => $order->id, 'public_id' => (string) Str::uuid(), 'status' => 'paid', 'reference' => 'verified-fixture']);
        }

        return $order;
    }

    public function test_preparation_pins_explicit_tariff_and_never_starts_an_unpaid_request(): void
    {
        $g = $this->graph();
        $charge = $this->prepare($g);
        self::assertSame(450000, $charge->amount_rial);
        self::assertSame('tariff-2026', $charge->tariff_snapshot['version']);
        self::assertNull($charge->run_id);
        self::assertNull(CaseFile::findOrFail($g['case'])->main_run_id);
        self::assertSame('prepared', $charge->submission->state);
        self::assertSame($charge->id, $this->charges->prepareAppraisal($g['case'], 2, 0, 'charge:prepare:'.$g['case'])->id);
        self::assertSame(1, Charge::where('case_id', $g['case'])->count());
    }

    public function test_fee_requires_explicit_published_rial_policy_and_active_owner(): void
    {
        $g = $this->graph(['amount_rial' => 10000, 'currency' => 'IRT', 'label' => 'Fee', 'version' => '1']);
        try {
            $this->prepare($g);
            self::fail('An implicit currency conversion was accepted.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('tariff', $exception->errors());
        }
        DB::table('users')->where('id', 2)->update(['restricted_at' => self::TIME]);
        $this->expectException(AuthorizationException::class);
        $this->prepare($g);
    }

    public function test_confirmed_linked_exact_order_grants_service_once(): void
    {
        $charge = $this->prepare($g = $this->graph());
        $order = $this->order($charge);
        $this->charges->fulfill($order);
        $this->charges->fulfill($order);
        self::assertSame('paid', $charge->fresh()->state);
        self::assertSame($order->id, (int) $charge->fresh()->settled_order_id);
        self::assertSame('settled', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame(1, $this->consumer->calls);
        self::assertSame(0, WorkflowRun::where('case_id', $g['case'])->count());
    }

    public function test_known_price_submission_never_receives_an_initial_fee(): void
    {
        $g = $this->graph();
        DB::table('appraisal_applicant_submissions')->where('id', $g['submission'])->update(['declared_price_known' => true, 'declared_value_rial' => 1000000]);
        $this->expectException(DomainException::class);
        $this->prepare($g);
    }

    public function test_recorded_amount_tariff_and_service_source_cannot_be_rewritten_or_deleted(): void
    {
        $charge = $this->prepare($this->graph());
        $other = $this->prepare($this->graph());
        $snapshot = $charge->tariff_snapshot;
        $changes = [
            'amount_rial' => $charge->amount_rial + 1,
            'tariff_snapshot' => array_replace($snapshot, ['version' => 'replacement-tariff']),
            'case_id' => $other->case_id,
            'submission_id' => $other->submission_id,
            'payer_id' => 1,
            'checkout_key' => bin2hex(random_bytes(32)),
        ];
        foreach ($changes as $attribute => $replacement) {
            $attempt = $charge->fresh();
            try {
                $attempt->forceFill([$attribute => $replacement])->save();
                self::fail('A recorded charge allowed its '.$attribute.' to be rewritten.');
            } catch (DomainException $exception) {
                self::assertSame('The recorded service charge and tariff are immutable.', $exception->getMessage());
            }
        }
        self::assertSame(450000, $charge->fresh()->amount_rial);
        self::assertSame($snapshot, $charge->fresh()->tariff_snapshot);
        self::assertSame((int) $charge->case_id, (int) $charge->fresh()->case_id);
        self::assertSame((int) $charge->submission_id, (int) $charge->fresh()->submission_id);
        try {
            $charge->fresh()->delete();
            self::fail('Financial source history was deleted.');
        } catch (DomainException $exception) {
            self::assertSame('Service charge history cannot be deleted.', $exception->getMessage());
            self::assertNotNull($charge->fresh());
        }
    }

    public function test_stale_unsettled_model_cannot_replace_the_actual_persisted_settlement(): void
    {
        $charge = $this->prepare($this->graph());
        $stale = $charge->fresh();
        self::assertNull($stale->settled_order_id);
        $first = $this->order($charge);
        $second = $this->order($charge, true, ['checkout_key' => bin2hex(random_bytes(32))]);
        $this->charges->fulfill($first);
        foreach ([$stale, $charge->fresh()] as $attempt) {
            try {
                $attempt->forceFill(['settled_order_id' => $second->id])->save();
                self::fail('A settled charge was rebound to a different payment order.');
            } catch (DomainException $exception) {
                self::assertSame('A charge may be settled by only one recorded order.', $exception->getMessage());
            }
        }
        self::assertSame($first->id, (int) $charge->fresh()->settled_order_id);
        self::assertSame('paid', $charge->fresh()->state);
    }

    public function test_payment_link_source_is_immutable_and_history_cannot_be_deleted(): void
    {
        $charge = $this->prepare($this->graph());
        $other = $this->prepare($this->graph());
        $order = $this->order($charge);
        $otherOrder = $this->order($other);
        $link = ChargeOrder::where('payment_order_id', $order->id)->firstOrFail();
        foreach (['charge_id' => $other->id, 'payment_order_id' => $otherOrder->id, 'linked_at' => now()->addDay()] as $attribute => $replacement) {
            try {
                $link->fresh()->forceFill([$attribute => $replacement])->save();
                self::fail('A payment link allowed its '.$attribute.' to be rewritten.');
            } catch (DomainException $exception) {
                self::assertSame('The recorded payment link is immutable.', $exception->getMessage());
            }
        }
        $link->forceFill(['reconciliation_state' => 'service_pending'])->save();
        self::assertSame('service_pending', $link->fresh()->reconciliation_state);
        self::assertSame($charge->id, (int) $link->fresh()->charge_id);
        self::assertSame($order->id, (int) $link->fresh()->payment_order_id);
        try {
            $link->fresh()->delete();
            self::fail('The recorded source-to-order link was deleted.');
        } catch (DomainException $exception) {
            self::assertSame('Payment link history cannot be deleted.', $exception->getMessage());
            self::assertNotNull($link->fresh());
        }
    }

    public function test_unverified_paid_row_cannot_grant_service_and_creates_independent_review(): void
    {
        $charge = $this->prepare($g = $this->graph());
        $order = $this->order($charge, true, [], false);
        $this->charges->fulfill($order);
        self::assertSame('pending', $charge->fresh()->state);
        self::assertSame('unverified', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame(0, $this->consumer->calls);
        $review = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail();
        self::assertSame('followup', $review->kind);
        self::assertSame('active', $review->lifecycle);
        self::assertNull(CaseFile::findOrFail($g['case'])->main_run_id);
    }

    public function test_an_unlinked_order_or_wrong_amount_preserves_payment_without_granting_service(): void
    {
        $charge = $this->prepare($this->graph());
        $order = $this->order($charge, false);
        $this->charges->fulfill($order);
        self::assertSame('pending', $charge->fresh()->state);
        self::assertSame('unlinked', WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail()->primaryStep->result['reason']);
        $charge = $this->prepare($this->graph());
        $order = $this->order($charge, true, ['total' => 450001]);
        $this->charges->fulfill($order);
        self::assertSame('mismatch', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame('paid', $order->fresh()->status);
        self::assertSame(0, $this->consumer->calls);
    }

    public function test_late_payment_after_service_cancellation_never_reopens_a_request(): void
    {
        $charge = $this->prepare($g = $this->graph());
        $order = $this->order($charge, true, ['status' => 'pending', 'paid_at' => null], false);
        $this->charges->cancelUnsettled(CaseFile::findOrFail($g['case']));
        self::assertSame('pending', $order->fresh()->status);
        self::assertSame('cancelled', $charge->fresh()->state);
        self::assertSame('awaiting_gateway', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame(1, WorkflowRun::where('case_id', $g['case'])->where('kind', 'followup')->count());
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        PaymentAttempt::create(['payment_order_id' => $order->id, 'public_id' => (string) Str::uuid(), 'status' => 'paid']);
        $this->charges->fulfill($order);
        self::assertSame('paid', $charge->fresh()->state);
        self::assertSame('late_payment', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame('late_payment', WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail()->primaryStep->result['reason']);
        self::assertSame(0, $this->consumer->calls);
        self::assertNull(CaseFile::findOrFail($g['case'])->main_run_id);
    }

    public function test_cancelled_service_gateway_failure_closes_only_its_financial_followup(): void
    {
        $charge = $this->prepare($g = $this->graph());
        $order = $this->order($charge, true, ['status' => 'review', 'paid_at' => null], false);
        $this->charges->cancelUnsettled(CaseFile::findOrFail($g['case']));
        $order->forceFill(['status' => 'failed'])->save();
        $this->charges->reconcile();
        self::assertSame('cancelled', $charge->fresh()->state);
        self::assertSame('failed', $order->fresh()->status);
        self::assertSame('cancelled_service', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame('closed', WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail()->lifecycle);
        self::assertNull(CaseFile::findOrFail($g['case'])->main_run_id);
    }

    public function test_duplicate_order_keeps_original_settlement_and_requires_its_own_review(): void
    {
        $charge = $this->prepare($this->graph());
        $first = $this->order($charge);
        $this->charges->fulfill($first);
        $duplicate = $this->order($charge, true, ['checkout_key' => bin2hex(random_bytes(32))]);
        $this->charges->fulfill($duplicate);
        self::assertSame($first->id, (int) $charge->fresh()->settled_order_id);
        self::assertSame('duplicate_payment', ChargeOrder::where('payment_order_id', $duplicate->id)->value('reconciliation_state'));
        self::assertSame(1, $this->consumer->calls);
    }

    public function test_financial_review_records_disposition_without_rewriting_money_or_reopening_main_run(): void
    {
        $charge = $this->prepare($g = $this->graph());
        $order = $this->order($charge);
        $main = $this->insert('appraisal_workflow_runs', ['case_id' => $g['case'], 'workflow_version_id' => $g['version'],
            'kind' => 'main', 'lifecycle' => 'closed', 'closed_at' => self::TIME, 'closure_reason' => 'withdrawn', 'creation_key' => 'fixture:closed-main']);
        DB::table('appraisal_cases')->where('id', $g['case'])->update(['main_run_id' => $main]);
        $this->charges->fulfill($order);
        $review = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail();
        $this->authorizer->denied[] = 'appraisal.financial.reconcile';
        try {
            $this->charges->resolveReconciliation($order->id, 1, 0, 'financial:review', 'refund_required', 'Cancelled before the service began.');
            self::fail('A reviewer with a revoked permission resolved money.');
        } catch (AuthorizationException) {
            self::assertSame('active', $review->fresh()->lifecycle);
        }
        $this->authorizer->denied = [];
        $resolved = $this->charges->resolveReconciliation($order->id, 1, 0, 'financial:review', 'refund_required', 'Cancelled before the service began.');
        self::assertSame('active', $resolved->lifecycle);
        self::assertSame('waiting', $resolved->primaryStep->state);
        self::assertSame('refund_required', $resolved->primaryStep->result['disposition']);
        self::assertSame('refund_pending', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame('paid', $order->fresh()->status);
        self::assertSame(450000, $order->fresh()->total);
        self::assertSame('closed', WorkflowRun::findOrFail($main)->lifecycle);
        self::assertSame('withdrawn', WorkflowRun::findOrFail($main)->closure_reason);
        self::assertSame(0, $this->consumer->calls);
        self::assertSame($resolved->id, $this->charges->resolveReconciliation($order->id, 1, 0, 'financial:review', 'refund_required', 'Cancelled before the service began.')->id);
    }

    public function test_temporarily_blocked_service_is_reconciled_without_repeating_money(): void
    {
        $charge = $this->prepare($this->graph());
        $order = $this->order($charge);
        $this->consumer->accept = false;
        $this->charges->fulfill($order);
        self::assertSame('paid', $charge->fresh()->state);
        self::assertSame('service_pending', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        $this->consumer->accept = true;
        $this->charges->reconcile();
        self::assertSame('settled', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        self::assertSame('closed', WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->firstOrFail()->lifecycle);
        self::assertSame(1, PaymentOrder::whereKey($order->id)->count());
    }

    public function test_nonpaid_order_is_rejected_and_gateway_io_is_forbidden_inside_a_case_transaction(): void
    {
        $charge = $this->prepare($this->graph());
        $order = $this->order($charge, true, ['status' => 'pending', 'paid_at' => null], false);
        try {
            $this->charges->fulfill($order);
            self::fail('An unconfirmed payment granted service.');
        } catch (DomainException) {
            self::assertSame('pending', $charge->fresh()->state);
        }
        $this->expectException(DomainException::class);
        $this->charges->checkout($charge->id, 2, 'fixture');
    }

    public function test_checkout_links_order_before_gateway_io_and_retries_reuse_the_core_order(): void
    {
        $charge = $this->prepare($this->graph());
        $container = Container::getInstance();
        $container->instance(SettingsStore::class, new class
        {
            public function value(string $group, string $key, ?string $default = null): ?string
            {
                return $group === 'payments' && $key === 'enabled' ? '1' : ($key === 'display_unit' ? 'IRR' : $default);
            }
        });
        PaymentProvider::create(['name' => 'fixture', 'enabled' => true, 'credentials' => ['token' => 'fixture-only']]);
        $registry = new PaymentGatewayRegistry;
        $registry->register('fixture', 'Fixture', ChargeFixtureGateway::class, [], 1);
        $settings = new PaymentSettings;
        $checkout = new PaymentCheckout($registry, $settings, new ClubPurchases($settings));
        $container->instance(PaymentCheckout::class, $checkout);
        $purposes = new PaymentPurposeRegistry;
        $purposes->register(AppraisalChargePurpose::PURPOSE, AppraisalChargePurpose::class);
        $container->instance(PaymentPurposeRegistry::class, $purposes);
        $container->instance(ChargeService::class, $this->charges);
        // Only this isolated :memory: fixture commits so external IO can be
        // asserted at transaction level zero. No host app or environment loaded.
        DB::commit();
        try {
            [$order, $redirect] = $this->charges->checkout($charge->id, 2, 'fixture');
            self::assertSame('https://payments.invalid/fixture', $redirect);
            self::assertSame('pending', $order->status);
            [$same] = $this->charges->checkout($charge->id, 2, 'fixture');
            self::assertSame($order->id, $same->id);
            self::assertSame(1, $order->attempts()->count());
            self::assertSame(1, ChargeOrder::where('charge_id', $charge->id)->count());
            $checkout->record($order->latestAttempt, new GatewayResult('failed', 'fixture-terminal'));
            [$retry] = $this->charges->checkout($charge->id, 2, 'fixture');
            self::assertSame($order->id, $retry->id);
            self::assertSame(2, $retry->attempts()->count());
            $checkout->record($retry->latestAttempt, new GatewayResult('paid', 'fixture-verified'));
            self::assertSame('paid', $charge->fresh()->state);
            self::assertSame('settled', ChargeOrder::where('payment_order_id', $order->id)->value('reconciliation_state'));
        } finally {
            DB::beginTransaction();
        }
    }
}

final class ChargeAuthorizer implements WorkflowAuthorizer
{
    public array $denied = [];

    public function knownAbility(string $ability): bool
    {
        return true;
    }

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId !== 1 || in_array($ability, $this->denied, true)) {
            throw new AuthorizationException;
        }
    }
}

final class ChargeFixtureGateway implements PaymentGateway
{
    public function start(PaymentAttempt $attempt, string $mobile): GatewayResult
    {
        if (DB::transactionLevel() !== 0 || ! ChargeOrder::where('payment_order_id', $attempt->payment_order_id)->exists()) {
            throw new \RuntimeException('Gateway IO occurred before the source link was committed.');
        }

        return new GatewayResult('pending', 'fixture', 'fixture-ref', redirect: 'https://payments.invalid/fixture');
    }

    public function verify(PaymentAttempt $attempt): GatewayResult
    {
        return new GatewayResult('paid', 'fixture-verified', 'fixture-ref');
    }
}
