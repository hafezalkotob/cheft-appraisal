<?php

namespace Cheft\Appraisal\Http;

use App\Models\PaymentOrder;
use App\Payments\PaymentCheckout;
use App\Payments\PaymentGatewayRegistry;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Operations\AppraisalChargePurpose;
use Cheft\Appraisal\Operations\ChargeService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ChargePaymentController
{
    public function __construct(private readonly ChargeService $charges, private readonly CaseAccess $access) {}

    public function show(Request $request, int $charge)
    {
        $charge = $this->ownCharge($request, $charge);
        $registry = app(PaymentGatewayRegistry::class);
        $gateways = [];
        foreach ($registry->available(array_keys($registry->all())) as $id => $definition) {
            if ($charge->amount_rial >= $definition['minimum']) {
                $gateways[$id] = __($definition['label']);
            }
        }

        return $this->privateView('appraisal::operations.payment', ['payment' => $this->chargeData($charge), 'gateways' => $gateways]);
    }

    public function start(Request $request, int $charge)
    {
        $record = $this->ownCharge($request, $charge);
        $input = $request->validate(['provider' => ['required', 'string', 'max:48']]);
        try {
            [$order, $destination] = $this->charges->checkout((int) $record->id, (int) $request->user()->id, $input['provider']);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['payment' => __('appraisal::payments-next.changed')]);
        }

        return to_route($destination ? 'appraisal.operations.payment.continue' : 'appraisal.operations.payment.result', $order->public_id, 303);
    }

    public function continue(Request $request, string $order)
    {
        [$payment, $charge] = $this->ownOrder($request, $order);
        $attempt = $payment->latestAttempt;
        $destination = $attempt?->redirect_url;
        abort_unless($payment->status === 'pending' && $attempt?->status === 'pending'
            && is_string($destination) && filter_var($destination, FILTER_VALIDATE_URL)
            && in_array(parse_url($destination, PHP_URL_SCHEME), ['http', 'https'], true)
            && in_array($charge->state, ['pending', 'payment_pending'], true), 409);

        return $this->privateView('appraisal::operations.payment-continue', ['destination' => $destination,
            'payment' => $this->chargeData($charge), 'result_url' => route('appraisal.operations.payment.result', $payment->public_id)]);
    }

    public function result(Request $request, string $order)
    {
        [$order, $charge, $link] = $this->ownOrder($request, $order);

        return $this->privateView('appraisal::operations.payment-result', ['payment' => $this->chargeData($charge) + [
            'order_number' => $order->orderNumber(), 'order_status' => $order->status, 'reconciliation' => $link->reconciliation_state,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'check_url' => in_array($order->status, PaymentOrder::OPEN, true) ? route('appraisal.operations.payment.check', $order->public_id) : null,
            'continue_url' => $order->status === 'pending' && $order->latestAttempt?->status === 'pending' && $order->latestAttempt?->redirect_url
                && in_array($charge->state, ['pending', 'payment_pending'], true) ? route('appraisal.operations.payment.continue', $order->public_id) : null,
        ]]);
    }

    public function check(Request $request, string $order)
    {
        [$record] = $this->ownOrder($request, $order);
        if (in_array($record->status, PaymentOrder::OPEN, true) && $record->latestAttempt) {
            app(PaymentCheckout::class)->verify($record->latestAttempt);
        }

        return to_route('appraisal.operations.payment.result', $record->public_id, 303);
    }

    public function review(Request $request, int $case, int $order)
    {
        $record = CaseFile::findOrFail($case);
        $payment = PaymentOrder::withTrashed()->findOrFail($order);
        // A mismatch in payment details is itself a review reason. Bind the
        // already-recorded financial run to the URL case rather than trusting
        // those damaged details to select a different case.
        abort_unless($payment->purpose === AppraisalChargePurpose::PURPOSE && WorkflowRun::where('case_id', $record->id)
            ->where('creation_key', 'charge-reconciliation:'.$payment->id)->exists(), 404);
        $this->access->authorizeStaff((int) $request->user()->id, 'appraisal.financial.reconcile', $record);
        $input = $request->validate(['run_version' => ['required', 'integer', 'min:0'], 'operation_key' => ['required', 'string', 'max:100'],
            'disposition' => ['required', 'string', 'in:refund_required,no_refund,service_unavailable,duplicate_acknowledged'], 'reason' => ['required', 'string', 'max:8000']]);
        try {
            $this->charges->resolveReconciliation($order, (int) $request->user()->id, (int) $input['run_version'], $input['operation_key'], $input['disposition'], $input['reason']);
        } catch (DomainException) {
            throw ValidationException::withMessages(['payment' => __('appraisal::payments-next.changed')]);
        }

        return to_route('appraisal.intake.show', $record->id, 303);
    }

    private function ownCharge(Request $request, int $id): Charge
    {
        $charge = Charge::where('payer_id', $request->user()->id)->findOrFail($id);
        $case = $charge->caseFile;
        abort_unless($case && (int) $case->user_id === (int) $request->user()->id && $case->applicant_form_id !== null, 404);

        return $charge;
    }

    private function ownOrder(Request $request, string $public): array
    {
        $order = PaymentOrder::withTrashed()->where('public_id', $public)->where('user_id', $request->user()->id)->where('purpose', AppraisalChargePurpose::PURPOSE)->firstOrFail();
        $link = ChargeOrder::where('payment_order_id', $order->id)->firstOrFail();
        $charge = $this->ownCharge($request, (int) $link->charge_id);
        abort_unless((int) ($order->details['case_id'] ?? 0) === (int) $charge->case_id && (int) ($order->details['charge_id'] ?? 0) === (int) $charge->id
            && ($order->details['service'] ?? null) === $charge->type, 404);

        return [$order, $charge, $link];
    }

    private function chargeData(Charge $charge): array
    {
        return ['id' => (int) $charge->id, 'case_id' => (int) $charge->case_id, 'tracking' => $charge->caseFile->tracking,
            'type' => $charge->type, 'amount_rial' => $charge->amount_rial, 'state' => $charge->state,
            'tariff_version' => $charge->tariff_snapshot['version'] ?? '', 'terms' => $charge->type === 'visit' ? ($charge->tariff_snapshot['terms'] ?? '') : '',
            'can_pay' => $this->charges->canCheckout($charge, (int) $charge->payer_id)];
    }

    private function privateView(string $view, array $data)
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
