<?php

namespace Cheft\Appraisal\Operations;

use App\Models\PaymentOrder;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\WorkflowRun;

/** Explicit financial summaries: no payment credentials, applicant identity or internal reasons leak. */
final class ChargePresenter
{
    public function __construct(private readonly CaseAccess $access) {}

    public function view(CaseFile $case, int $actorId): array
    {
        $owner = $this->access->owns($actorId, $case);
        $mayReview = ! $owner && $this->access->isAllowed($actorId, 'appraisal.financial.reconcile', $case)
            && $this->access->canView($actorId, $case);
        $charges = Charge::where('case_id', $case->id)->orderBy('id')->get()->map(function (Charge $charge) use ($owner): array {
            $link = $charge->orders()->latest('id')->first();
            $order = $link?->paymentOrder;

            return ['id' => (int) $charge->id, 'type' => $charge->type, 'amount_rial' => $charge->amount_rial, 'state' => $charge->state,
                'payment_status' => $order?->status, 'reconciliation' => $link?->reconciliation_state,
                'pay_url' => $owner && app(ChargeService::class)->canCheckout($charge, (int) $charge->payer_id) ? route('appraisal.operations.payment.show', $charge->id) : null,
                'result_url' => $owner && $order ? route('appraisal.operations.payment.result', $order->public_id) : null];
        })->all();
        $reviews = [];
        if ($mayReview) {
            foreach (WorkflowRun::where('case_id', $case->id)->where('kind', 'followup')->whereHas('primaryStep.definition', fn ($query) => $query->where('code', 'financial.reconciliation'))->orderBy('id')->get() as $run) {
                $step = $run->primaryStep;
                if ((int) $step->assigned_to !== $actorId && (int) $step->followup_user_id !== $actorId
                    && ! $this->access->isAllowed($actorId, 'appraisal.cases.supervise', $case)
                    && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step)) {
                    continue;
                }
                $result = $step->result ?? [];
                $orderId = (int) ($result['payment_order_id'] ?? 0);
                $order = PaymentOrder::withTrashed()->find($orderId);
                $canResolve = $run->lifecycle === 'active' && $order?->status === 'paid' && ($result['disposition'] ?? null) !== 'refund_required'
                    && ((int) $step->assigned_to === $actorId || $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step));
                $reviews[] = ['order_id' => $orderId, 'run_id' => (int) $run->id, 'run_version' => (int) $run->lock_version,
                    'state' => $run->lifecycle, 'reason' => $result['reason'] ?? '', 'disposition' => $result['disposition'] ?? null,
                    'payment_status' => $order?->status, 'amount_rial' => $order?->total, 'can_resolve' => $canResolve];
            }
        }

        return ['items' => $charges, 'reviews' => $reviews];
    }
}
