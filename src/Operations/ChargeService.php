<?php

namespace Cheft\Appraisal\Operations;

use App\Models\PaymentOrder;
use App\Models\User;
use App\Payments\PaymentCheckout;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\VisitQuote;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Module service entitlement only. Money, attempts and gateway verification belong to the core. */
final class ChargeService
{
    public function __construct(private readonly CaseAccess $access) {}

    public function canCheckout(Charge $charge, int $actorId): bool
    {
        $case = $charge->caseFile;
        if (! $case || ! in_array($charge->state, ['pending', 'payment_pending'], true)) {
            return false;
        }
        try {
            $this->owner($case, $actorId);
        } catch (AuthorizationException) {
            return false;
        }

        return $this->serviceCurrent($case, $charge, true);
    }

    public function prepareAppraisal(int $caseId, int $actorId, int $expectedCaseVersion, string $operationKey): Charge
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'charge.prepare_appraisal', 'case_id' => $caseId, 'actor_id' => $actorId]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedCaseVersion, $operationKey, $fingerprint): Charge {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            $this->owner($case, $actorId);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return Charge::findOrFail($event->data['result']['charge_id']);
            }
            Operations::expect($case->lock_version, $expectedCaseVersion, 'case');
            $submission = $case->currentSubmission()->lockForUpdate()->firstOrFail();
            if ($case->main_run_id !== null || $case->submitted_at !== null || $submission->state !== 'prepared' || $submission->declared_price_known) {
                throw new DomainException('Only a prepared unknown-price request needs an initial appraisal charge.');
            }
            $existing = Charge::where('case_id', $case->id)->where('submission_id', $submission->id)->first();
            if ($existing) {
                return $existing;
            }
            $version = WorkflowVersion::findOrFail($case->initial_workflow_version_id);
            $this->financeConfigured($case, $version);
            $tariff = $version->policy_snapshot['appraisal_fee'] ?? null;
            if ($version->state !== 'published' || ! in_array($version->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true) || ! is_array($tariff)
                || ! is_int($tariff['amount_rial'] ?? null) || $tariff['amount_rial'] < 1 || $tariff['amount_rial'] > 1_000_000_000_000
                || ($tariff['currency'] ?? null) !== 'IRR' || ! is_string($tariff['label'] ?? null) || trim($tariff['label']) === '' || mb_strlen($tariff['label']) > 200
                || ! is_string($tariff['version'] ?? null) || trim($tariff['version']) === '' || strlen($tariff['version']) > 100) {
                throw ValidationException::withMessages(['tariff' => 'Publish an explicit rial appraisal tariff before collecting a fee.']);
            }
            $charge = Charge::create([
                'case_id' => $case->id, 'run_id' => null, 'submission_id' => $submission->id, 'type' => 'appraisal',
                'payer_id' => $actorId, 'amount_rial' => $tariff['amount_rial'], 'state' => 'pending', 'checkout_key' => bin2hex(random_bytes(32)),
                'tariff_snapshot' => ['currency' => 'IRR', 'label' => $tariff['label'], 'version' => $tariff['version'],
                    'amount_rial' => $tariff['amount_rial'], 'workflow_version_id' => $version->id, 'submission_id' => $submission->id],
            ]);
            Operations::bump($case);
            Operations::record($case, null, null, $actorId, 'charge.prepared', $operationKey, $fingerprint, ['charge_id' => $charge->id]);

            return $charge;
        }, 3);
    }

    public function prepareVisit(int $quoteId, int $actorId, string $operationKey): Charge
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'charge.prepare_visit', 'quote_id' => $quoteId, 'actor_id' => $actorId]);

        return DB::transaction(function () use ($quoteId, $actorId, $operationKey, $fingerprint): Charge {
            $reference = VisitQuote::with('visit.run')->findOrFail($quoteId);
            [$case, $run] = Operations::lockRun((int) $reference->visit->run_id);
            $this->owner($case, $actorId);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return Charge::findOrFail($event->data['result']['charge_id']);
            }
            $quote = VisitQuote::query()->lockForUpdate()->findOrFail($quoteId);
            $visit = $quote->visit()->lockForUpdate()->firstOrFail();
            $this->financeConfigured($case, $run->definition);
            if ($run->lifecycle !== 'active' || (int) $case->main_run_id !== (int) $run->id || $visit->state !== 'payment_due'
                || $quote->billing_kind !== 'payable' || $quote->total_rial < 1 || $quote->total_rial > 1_000_000_000_000
                || (int) $quote->accepted_by !== $actorId || $quote->accepted_at === null
                || (int) $visit->quotes()->reorder()->latest('version_no')->value('id') !== (int) $quote->id) {
                throw new DomainException('Only the latest accepted payable visit quote can create a charge.');
            }
            if ($existing = Charge::where('visit_quote_id', $quote->id)->first()) {
                return $existing;
            }
            $source = $run->primaryStep()->firstOrFail();
            if ((int) $source->mission_id !== (int) $visit->mission_id || (int) $visit->mission->case_id !== (int) $case->id) {
                throw new DomainException('The visit and current technical mission must belong to this request.');
            }
            $charge = Charge::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'source_instance_id' => $source->id,
                'visit_quote_id' => $quote->id, 'type' => 'visit', 'payer_id' => $actorId, 'amount_rial' => $quote->total_rial,
                'state' => 'pending', 'checkout_key' => bin2hex(random_bytes(32)),
                'tariff_snapshot' => ['currency' => 'IRR', 'label' => 'On-site artwork visit', 'quote_id' => $quote->id,
                    'version' => $quote->version_no, 'base_rial' => $quote->base_rial, 'adjustments' => $quote->adjustments,
                    'amount_rial' => $quote->total_rial, 'terms' => $quote->terms],
            ]);
            Operations::bump($case);
            Operations::record($case, $run, $source, $actorId, 'charge.prepared', $operationKey, $fingerprint, ['charge_id' => $charge->id]);

            return $charge;
        }, 3);
    }

    /** Must be called outside all application transactions: starting a gateway is external IO. */
    public function checkout(int $chargeId, int $actorId, string $provider): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('Start checkout after the case transaction has committed.');
        }
        $charge = Charge::findOrFail($chargeId);
        $case = $charge->caseFile()->firstOrFail();
        $this->owner($case, $actorId);
        $details = $this->details($charge);

        // Core takes user -> order locks. Its preparation hook takes case -> charge,
        // links the exact order before a redirect can exist, and performs no IO.
        return app(PaymentCheckout::class)->startService(User::findOrFail($actorId), AppraisalChargePurpose::PURPOSE,
            $charge->amount_rial, $details, $provider, $charge->checkout_key,
            function (PaymentOrder $order) use ($chargeId, $actorId, $details): void {
                $reference = Charge::findOrFail($chargeId);
                $case = CaseFile::query()->lockForUpdate()->findOrFail($reference->case_id);
                $charge = Charge::query()->lockForUpdate()->findOrFail($chargeId);
                $this->owner($case, $actorId);
                if ($details !== $this->details($charge) || ! $this->matches($order, $case, $charge)) {
                    throw new DomainException('This checkout no longer matches the recorded service.');
                }
                if ($charge->state === 'paid' && (int) $charge->settled_order_id === (int) $order->id) {
                    return;
                }
                if (! in_array($charge->state, ['pending', 'payment_pending'], true) || ! $this->serviceCurrent($case, $charge, true)) {
                    throw new DomainException('This service cannot be paid in its current state.');
                }
                $link = ChargeOrder::where('payment_order_id', $order->id)->first();
                if ($link && (int) $link->charge_id !== (int) $charge->id) {
                    throw new DomainException('The payment order is already linked to another charge.');
                }
                if (! $link) {
                    ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $order->id, 'linked_at' => now(), 'reconciliation_state' => 'linked']);
                }
                $charge->forceFill(['state' => 'payment_pending'])->save();
                $key = 'charge:checkout:'.$order->id;
                $fingerprint = Operations::fingerprint(['order_id' => $order->id, 'charge_id' => $charge->id]);
                if (! Operations::replay($case, $key, $fingerprint)) {
                    Operations::bump($case);
                    Operations::record($case, $charge->run, $charge->sourceInstance, $actorId, 'charge.checkout_created', $key, $fingerprint, ['charge_id' => $charge->id, 'order_id' => $order->id]);
                }
            });
    }

    /** Called only by the core inside its verified order settlement transaction. */
    public function fulfill(PaymentOrder $order): void
    {
        $order->refresh();
        if (DB::transactionLevel() < 1 || $order->purpose !== AppraisalChargePurpose::PURPOSE || $order->status !== 'paid' || ! $order->paid_at
            || ! PaymentOrder::whereKey($order->id)->where('status', 'paid')->whereNotNull('paid_at')->exists()) {
            throw new DomainException('A persisted payment confirmed by the core is required.');
        }
        $linkReference = ChargeOrder::where('payment_order_id', $order->id)->first();
        $reference = Charge::find($linkReference?->charge_id ?? ($order->details['charge_id'] ?? null));
        $caseId = $reference?->case_id ?? ($order->details['case_id'] ?? null);
        $case = CaseFile::withTrashed()->lockForUpdate()->find($caseId);
        if (! $case || ! $case->initial_workflow_version_id || ! $linkReference && (int) $case->user_id !== (int) $order->user_id) {
            // Preserve a genuine core payment even if a damaged/removed source is
            // unmappable; the reconcile command reports it for financial review.
            return;
        }
        $charge = $reference ? Charge::query()->lockForUpdate()->findOrFail($reference->id) : null;
        $link = ChargeOrder::where('payment_order_id', $order->id)->lockForUpdate()->first();
        if ($link && in_array($link->reconciliation_state, ['reviewed', 'refund_pending'], true)) {
            return;
        }
        if ($charge && $link && (int) $link->charge_id === (int) $charge->id && $charge->settled_order_id !== null
            && (int) $charge->settled_order_id !== (int) $order->id && $this->matches($order, $case, $charge, false)
            && $order->attempts()->where('status', 'paid')->exists()) {
            $link->forceFill(['reconciliation_state' => 'duplicate_payment'])->save();
            $this->reconciliation($case, $order, $charge, 'duplicate_payment');

            return;
        }
        $reason = ! $order->attempts()->where('status', 'paid')->exists() ? 'unverified'
            : (! $charge ? 'unlinked' : (! $this->matches($order, $case, $charge) ? 'mismatch'
                : (! $link || (int) $link->charge_id !== (int) $charge->id ? 'unlinked' : null)));
        if ($reason !== null) {
            if ($link) {
                $link->forceFill(['reconciliation_state' => $reason])->save();
            }
            $this->reconciliation($case, $order, $charge, $reason);

            return;
        }
        if (in_array($link->reconciliation_state, ['settled', 'late_payment', 'duplicate_payment', 'mismatch', 'unlinked', 'unverified', 'reviewed'], true)) {
            return;
        }
        if ($charge->settled_order_id !== null && (int) $charge->settled_order_id !== (int) $order->id) {
            $link->forceFill(['reconciliation_state' => 'duplicate_payment'])->save();
            $this->reconciliation($case, $order, $charge, 'duplicate_payment');

            return;
        }
        $cancelled = $charge->state === 'cancelled';
        if ($charge->state !== 'paid') {
            $charge->forceFill(['state' => 'paid', 'settled_order_id' => $order->id])->save();
        }
        $current = ! $cancelled && $this->serviceCurrent($case, $charge, false);
        $applied = $current && ($charge->type === 'appraisal'
            ? app(CaseService::class)->finalizePaidSubmission($charge)
            : app(VisitService::class)->confirmPayment($charge));
        $case->refresh();
        $state = $applied ? 'settled' : ($current ? 'service_pending' : 'late_payment');
        $link->forceFill(['reconciliation_state' => $state])->save();
        $key = 'charge:paid:'.$order->id;
        $fingerprint = Operations::fingerprint(['order_id' => $order->id, 'charge_id' => $charge->id]);
        if (! Operations::replay($case, $key, $fingerprint)) {
            Operations::bump($case);
            Operations::record($case, $charge->run, $charge->sourceInstance, (int) $case->user_id, 'charge.payment_confirmed', $key, $fingerprint,
                ['charge_id' => $charge->id, 'order_id' => $order->id, 'service_applied' => $applied]);
        }
        if (! $applied) {
            $this->reconciliation($case, $order, $charge, $state);
        } else {
            $this->closeAutomaticReview($order);
        }
    }

    /** Caller holds the case lock. Cancel entitlement only; an unknown gateway outcome stays unknown in the core. */
    public function cancelUnsettled(CaseFile $case): int
    {
        if (DB::transactionLevel() < 1) {
            throw new DomainException('Cancel service charges inside the case transaction.');
        }

        $charges = Charge::where('case_id', $case->id)->whereIn('state', ['pending', 'payment_pending'])->get();
        foreach ($charges as $charge) {
            $charge->forceFill(['state' => 'cancelled'])->save();
            foreach ($charge->orders as $link) {
                // Read only: never acquire an existing order lock from a case lock.
                $order = $link->paymentOrder;
                if ($order && in_array($order->status, PaymentOrder::OPEN, true)) {
                    $link->forceFill(['reconciliation_state' => 'awaiting_gateway'])->save();
                    $this->reconciliation($case, $order, $charge, 'pending_gateway');
                }
            }
        }

        return $charges->count();
    }

    /** Replays committed confirmed payments; never queries a gateway or rewrites financial facts. */
    public function reconcile(): int
    {
        $this->reconcileCancelledCheckouts();
        PaymentOrder::withTrashed()->where('purpose', AppraisalChargePurpose::PURPOSE)->where('status', 'paid')->whereNotNull('paid_at')
            ->where(function ($query): void {
                $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('appraisal_charge_orders')->whereColumn('payment_order_id', 'payment_orders.id'))
                    ->orWhereIn('id', ChargeOrder::whereIn('reconciliation_state', ['linked', 'service_pending'])->select('payment_order_id'));
            })->orderBy('id')->chunkById(100, function ($orders): void {
                foreach ($orders as $reference) {
                    DB::transaction(function () use ($reference): void {
                        if ($reference->user_id) {
                            User::withTrashed()->whereKey($reference->user_id)->lockForUpdate()->first();
                        }
                        $this->fulfill(PaymentOrder::withTrashed()->lockForUpdate()->findOrFail($reference->id));
                    }, 3);
                }
            });

        return PaymentOrder::withTrashed()->where('purpose', AppraisalChargePurpose::PURPOSE)->where('status', 'paid')->whereNotNull('paid_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('appraisal_charge_orders')->whereColumn('payment_order_id', 'payment_orders.id')
                ->whereIn('reconciliation_state', ['settled', 'reviewed']))->count()
            + ChargeOrder::where('reconciliation_state', 'awaiting_gateway')->count();
    }

    /** Records a review disposition; refund execution and the original core order are never fabricated. */
    public function resolveReconciliation(int $orderId, int $actorId, int $expectedRunVersion, string $operationKey, string $disposition, string $reason): WorkflowRun
    {
        Operations::key($operationKey);
        $reason = trim($reason);
        if (! in_array($disposition, ['refund_required', 'no_refund', 'service_unavailable', 'duplicate_acknowledged'], true) || $reason === '' || mb_strlen($reason) > 8000) {
            throw ValidationException::withMessages(['reason' => 'A financial review disposition and reason are required.']);
        }
        $fingerprint = Operations::fingerprint(['operation' => 'charge.review', 'order_id' => $orderId, 'actor_id' => $actorId, 'disposition' => $disposition, 'reason' => $reason]);

        return DB::transaction(function () use ($orderId, $actorId, $expectedRunVersion, $operationKey, $disposition, $reason, $fingerprint): WorkflowRun {
            $reference = PaymentOrder::withTrashed()->findOrFail($orderId);
            if ($reference->user_id) {
                User::withTrashed()->whereKey($reference->user_id)->lockForUpdate()->first();
            }
            $order = PaymentOrder::withTrashed()->lockForUpdate()->findOrFail($orderId);
            $referenceRun = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$orderId)->firstOrFail();
            [$case, $run] = Operations::lockRun((int) $referenceRun->id);
            $step = $run->primaryStep()->lockForUpdate()->firstOrFail();
            $this->access->authorizeStaff($actorId, 'appraisal.financial.reconcile', $case, $step);
            if ((int) $step->assigned_to !== $actorId && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step)) {
                throw new AuthorizationException;
            }
            if (Operations::replay($case, $operationKey, $fingerprint)) {
                return $run;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'financial review');
            if ($run->lifecycle !== 'active' || $step->definition->code !== 'financial.reconciliation' || $order->status !== 'paid') {
                throw new DomainException('This financial review is no longer open.');
            }
            $charge = Charge::where('case_id', $case->id)->find($step->result['charge_id'] ?? null);
            if (! $charge) {
                throw new DomainException('Repair the missing service reference before completing its financial review.');
            }
            if (($step->result['disposition'] ?? null) === 'refund_required') {
                throw new DomainException('The recorded refund obligation requires separate documented financial execution.');
            }
            $refund = $disposition === 'refund_required';
            $step->forceFill(['state' => $refund ? 'waiting' : 'completed', 'ended_at' => $refund ? null : now(), 'lock_version' => (int) $step->lock_version + 1,
                'result' => array_merge($step->result ?? [], ['disposition' => $disposition, 'review_reason' => $reason, 'reviewed_by' => $actorId])])->save();
            if (! $refund) {
                $run->forceFill(['lifecycle' => 'closed', 'closed_at' => now(), 'closure_reason' => 'completed'])->save();
            }
            $link = ChargeOrder::where('payment_order_id', $orderId)->first();
            if ($link) {
                $link->forceFill(['reconciliation_state' => $refund ? 'refund_pending' : 'reviewed'])->save();
            } else {
                ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $orderId, 'linked_at' => now(), 'reconciliation_state' => $refund ? 'refund_pending' : 'reviewed']);
            }
            Operations::bump($case, $run);
            Operations::record($case, $run, $step, $actorId, 'charge.reconciliation_reviewed', $operationKey, $fingerprint,
                ['order_id' => $orderId, 'disposition' => $disposition], ['reason' => $reason]);

            return $run->refresh();
        }, 3);
    }

    private function owner(CaseFile $case, int $actorId): void
    {
        $actor = User::find($actorId);
        if (! $actor || $actor->isRestricted() || ! $this->access->owns($actorId, $case) || $case->trashed()) {
            throw new AuthorizationException;
        }
    }

    private function details(Charge $charge): array
    {
        return ['title' => $charge->tariff_snapshot['label'] ?? 'Artwork appraisal', 'case_id' => (int) $charge->case_id,
            'charge_id' => (int) $charge->id, 'service' => $charge->type, 'submission_id' => $charge->submission_id ? (int) $charge->submission_id : null,
            'visit_quote_id' => $charge->visit_quote_id ? (int) $charge->visit_quote_id : null, 'currency' => 'IRR',
            'tariff_digest' => Operations::fingerprint($charge->tariff_snapshot)];
    }

    private function matches(PaymentOrder $order, CaseFile $case, Charge $charge, bool $compareCheckout = true): bool
    {
        return $order->purpose === AppraisalChargePurpose::PURPOSE && (int) $order->user_id === (int) $case->user_id
            && (int) $charge->payer_id === (int) $case->user_id && $charge->amount_rial > 0 && $order->total === $charge->amount_rial
            && $order->subtotal === $charge->amount_rial && $order->credit === 0 && $order->tax === 0 && $order->details === $this->details($charge)
            && (! $compareCheckout || hash_equals((string) $charge->checkout_key, (string) $order->checkout_key));
    }

    private function serviceCurrent(CaseFile $case, Charge $charge, bool $forCheckout): bool
    {
        if ($case->trashed() || (int) $case->user_id !== (int) $charge->payer_id) {
            return false;
        }
        if ($charge->type === 'appraisal') {
            $submission = $charge->submission;

            return $submission && (int) $submission->case_id === (int) $case->id && (int) $case->current_submission_id === (int) $submission->id
                && ! $submission->declared_price_known && ($submission->state === 'prepared' && $case->main_run_id === null
                    || ! $forCheckout && $submission->state === 'submitted' && $case->main_run_id !== null && $case->mainRun?->lifecycle !== 'closed');
        }
        if ($charge->type !== 'visit' || ! $charge->visit_quote_id || ! $charge->run_id) {
            return false;
        }
        $run = $charge->run;
        $quote = $charge->visitQuote;
        $visit = $quote?->visit;
        if (! $run || ! $quote || ! $visit || $run->lifecycle === 'closed' || (int) $case->main_run_id !== (int) $run->id
            || (int) $run->case_id !== (int) $case->id || (int) $visit->run_id !== (int) $run->id || $quote->billing_kind !== 'payable'
            || (int) $quote->accepted_by !== (int) $charge->payer_id || ! $quote->accepted_at || $quote->total_rial !== $charge->amount_rial
            || $quote->terms !== ($charge->tariff_snapshot['terms'] ?? null) || $quote->adjustments !== ($charge->tariff_snapshot['adjustments'] ?? null)
            || (int) $visit->quotes()->reorder()->latest('version_no')->value('id') !== (int) $quote->id
            || ! in_array($visit->state, $forCheckout ? ['payment_due'] : ['payment_due', 'ready_to_schedule', 'scheduled', 'performed'], true)) {
            return false;
        }

        $step = $run->primaryStep;
        if (! $step || (int) $step->mission_id !== (int) $visit->mission_id || $visit->mission->ended_at !== null) {
            return false;
        }

        return ! $forCheckout || $run->lifecycle === 'active' && ! Hold::where('run_id', $run->id)->whereNull('released_at')
            ->where(fn ($query) => $query->whereIn('scope', ['all', 'main_service', 'visit'])->orWhere('target_instance_id', $step->id))->exists();
    }

    private function reconciliation(CaseFile $case, PaymentOrder $order, ?Charge $charge, string $reason): void
    {
        $creationKey = 'charge-reconciliation:'.$order->id;
        if ($existing = WorkflowRun::where('creation_key', $creationKey)->first()) {
            if ($existing->lifecycle === 'active') {
                $existing->primaryStep->forceFill(['result' => array_merge($existing->primaryStep->result ?? [], ['reason' => $reason])])->save();
            }

            return;
        }
        $version = $charge?->run?->definition ?? WorkflowVersion::findOrFail($case->initial_workflow_version_id);
        $definition = WorkflowStep::where('workflow_version_id', $version->id)->where('code', 'financial.reconciliation')->first();
        if (! $definition || ($definition->policy['is_primary'] ?? true) !== false || $definition->scope !== 'financial_reconciliation') {
            $fingerprint = Operations::fingerprint(['order_id' => $order->id, 'charge_id' => $charge?->id]);
            if (! Operations::replay($case, $creationKey.':unassigned', $fingerprint)) {
                Operations::record($case, null, null, (int) $case->user_id, 'charge.reconciliation_unassigned', $creationKey.':unassigned', $fingerprint,
                    ['order_id' => $order->id, 'reason' => $reason]);
            }

            return;
        }
        $reviewer = (int) ($version->policy_snapshot['financial_reviewer_id'] ?? 0);
        $reviewer = User::withTrashed()->whereKey($reviewer)->exists() ? $reviewer : (int) $case->supervisor_id;
        $assigned = $this->access->isAllowed($reviewer, 'appraisal.cases.view', $case) && $this->access->isAllowed($reviewer, 'appraisal.financial.reconcile', $case) ? $reviewer : null;
        $run = WorkflowRun::create(['case_id' => $case->id, 'workflow_version_id' => $version->id, 'kind' => 'followup',
            'lifecycle' => 'active', 'opened_at' => now(), 'creation_key' => $creationKey]);
        $step = StepInstance::create(['run_id' => $run->id, 'workflow_version_id' => $version->id, 'step_definition_id' => $definition->id,
            'assigned_to' => $assigned, 'followup_user_id' => $reviewer, 'waiting_party' => 'staff', 'state' => 'ready', 'entered_at' => now(),
            'creation_key' => $creationKey.':review', 'result' => ['charge_id' => $charge?->id, 'payment_order_id' => $order->id, 'reason' => $reason]]);
        $run->forceFill(['primary_step_instance_id' => $step->id])->save();
        $fingerprint = Operations::fingerprint(['order_id' => $order->id, 'charge_id' => $charge?->id]);
        Operations::bump($case);
        Operations::record($case, $run, $step, (int) $case->user_id, 'charge.reconciliation_required', $creationKey, $fingerprint,
            ['order_id' => $order->id, 'reason' => $reason]);
    }

    private function closeAutomaticReview(PaymentOrder $order): void
    {
        $run = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->first();
        if (! $run || $run->lifecycle !== 'active') {
            return;
        }
        $run->primaryStep->forceFill(['state' => 'completed', 'ended_at' => now(), 'result' => array_merge($run->primaryStep->result ?? [], ['service_applied' => true])])->save();
        $run->forceFill(['lifecycle' => 'closed', 'closure_reason' => 'completed', 'closed_at' => now(), 'lock_version' => (int) $run->lock_version + 1])->save();
    }

    private function financeConfigured(CaseFile $case, WorkflowVersion $version): void
    {
        $reviewer = (int) ($version->policy_snapshot['financial_reviewer_id'] ?? 0);
        if (! in_array($version->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true) || ! WorkflowStep::where('workflow_version_id', $version->id)
            ->where('code', 'financial.reconciliation')->where('scope', 'financial_reconciliation')->exists()
            || ! $this->access->isAllowed($reviewer, 'appraisal.cases.view', $case)
            || ! $this->access->isAllowed($reviewer, 'appraisal.financial.reconcile', $case)) {
            throw ValidationException::withMessages(['tariff' => 'Configure an available financial reviewer and reconciliation step before collecting a fee.']);
        }
    }

    private function reconcileCancelledCheckouts(): void
    {
        ChargeOrder::where('reconciliation_state', 'awaiting_gateway')->orderBy('id')->chunkById(100, function ($links): void {
            foreach ($links as $reference) {
                DB::transaction(function () use ($reference): void {
                    $order = $reference->paymentOrder;
                    if (! $order || ! in_array($order->status, ['paid', 'failed', 'cancelled'], true)) {
                        return;
                    }
                    if ($order->user_id) {
                        User::withTrashed()->whereKey($order->user_id)->lockForUpdate()->first();
                    }
                    $order = PaymentOrder::withTrashed()->lockForUpdate()->findOrFail($order->id);
                    if ($order->status === 'paid' && $order->paid_at) {
                        $this->fulfill($order);

                        return;
                    }
                    if (! in_array($order->status, ['failed', 'cancelled'], true)) {
                        return;
                    }
                    $charge = $reference->charge;
                    $case = CaseFile::withTrashed()->lockForUpdate()->findOrFail($charge->case_id);
                    $link = ChargeOrder::lockForUpdate()->findOrFail($reference->id);
                    if ($link->reconciliation_state !== 'awaiting_gateway') {
                        return;
                    }
                    $link->forceFill(['reconciliation_state' => 'cancelled_service'])->save();
                    $run = WorkflowRun::where('creation_key', 'charge-reconciliation:'.$order->id)->first();
                    if ($run && $run->lifecycle === 'active') {
                        $run->primaryStep->forceFill(['state' => 'completed', 'ended_at' => now(),
                            'result' => array_merge($run->primaryStep->result ?? [], ['gateway_terminal' => $order->status])])->save();
                        $run->forceFill(['lifecycle' => 'closed', 'closed_at' => now(), 'closure_reason' => 'completed', 'lock_version' => (int) $run->lock_version + 1])->save();
                    }
                    $key = 'charge:cancelled-checkout:'.$order->id;
                    $fingerprint = Operations::fingerprint(['order_id' => $order->id]);
                    if (! Operations::replay($case, $key, $fingerprint)) {
                        Operations::bump($case);
                        Operations::record($case, $run, $run?->primaryStep, (int) $case->user_id, 'charge.cancelled_checkout_resolved', $key, $fingerprint,
                            ['order_id' => $order->id, 'gateway_status' => $order->status]);
                    }
                }, 3);
            }
        });
    }
}
