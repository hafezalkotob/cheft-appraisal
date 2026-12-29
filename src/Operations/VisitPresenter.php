<?php

namespace Cheft\Appraisal\Operations;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\VisitQuote;
use Illuminate\Database\Eloquent\Builder;

/** Explicit, identity-free visit data for authorized case participants. */
final class VisitPresenter
{
    public function __construct(private readonly CaseAccess $access) {}

    public function view(CaseFile $case, int $actorId): ?array
    {
        $run = $case->mainRun;
        if (! $run || ! in_array($run->definition->runtime_contract, [OperationsRuntime::CONTRACT, 'ravi.review.v1', 'ravi.contract.v1'], true) || ! $this->access->canView($actorId, $case)) {
            return null;
        }
        $step = $run->primaryStep;
        $missions = ReviewMission::where('run_id', $run->id);
        $mission = $step?->mission_id ? $missions->find($step->mission_id) : $missions->orderByDesc('sequence_no')->first();
        $visit = $mission ? Visit::where('mission_id', $mission->id)->orderByDesc('sequence_no')->first() : null;
        if (! $mission && ! $visit) {
            return null;
        }
        $quote = $visit ? VisitQuote::where('visit_id', $visit->id)->orderByDesc('version_no')->first() : null;
        $blocked = $step && Hold::where('run_id', $run->id)->whereNull('released_at')
            ->where(fn (Builder $q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists();
        $account = User::find($actorId);
        $expertCurrent = $mission && $mission->ended_at === null && $this->access->isAllowed((int) $mission->expert_id, 'appraisal.technical.review', $case)
            && $this->access->isAllowed((int) $mission->expert_id, 'appraisal.cases.view', $case);
        $ready = $account && ! $account->isRestricted() && $run->lifecycle === 'active' && $step && ! $blocked && $expertCurrent
            && in_array($step->state, ['ready', 'waiting', 'in_progress'], true);
        $owner = $this->access->owns($actorId, $case);
        $expert = ! $owner && $mission && (int) $mission->expert_id === $actorId && $this->access->isAllowed($actorId, 'appraisal.technical.review', $case, $step)
            && $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step);
        $coordinate = ! $owner && $visit && (int) $visit->coordinator_id === $actorId && $this->access->isAllowed($actorId, 'appraisal.visits.coordinate', $case, $step)
            && $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step);
        $actions = [];
        $code = $step?->definition->code;
        $heldForVisit = $visit && $visit->method === 'ravi' && in_array($visit->state, ['awaiting_receipt', 'ready_to_schedule'], true)
            && CustodySession::where('artwork_id', $case->artwork_id)->whereKey($case->artwork?->active_custody_session_id)
                ->where('state', 'held')->whereNull('closed_at')->whereNotNull('received_at')
                ->when($visit->custody_session_id !== null, fn (Builder $q) => $q->whereKey($visit->custody_session_id))
                ->whereHas('movements', fn (Builder $q) => $q->where('kind', 'receipt'))->exists();
        $readyToSchedule = $ready && $visit && in_array($code, ['visit.customer_fee_due', 'custody.awaiting_receipt', 'visit.scheduling'], true)
            && ($visit->method === 'ravi' ? $heldForVisit : $visit->state === 'ready_to_schedule');
        if ($ready) {
            if ($expert && $code === 'technical.documents_review' && (! $visit || in_array($visit->state, ['performed', 'cancelled'], true))) {
                $actions[] = 'request_visit';
            }
            if ($owner && $account->mobile && $account->mobile_verified_at && $code === 'visit.method_selection' && $visit?->state === 'requested') {
                array_push($actions, 'choose_ravi', 'choose_onsite');
            }
            if ($coordinate && $code === 'visit.customer_quote' && $visit->state === 'awaiting_quote') {
                $actions[] = 'offer_quote';
            }
            if ($quote && $quote->accepted_at === null && $visit?->state === 'quote_offered' && $code === 'visit.customer_fee_due') {
                if ($owner && $account->mobile && $account->mobile_verified_at) {
                    $actions[] = 'accept_quote';
                }
                if ($coordinate && ! $quote->charges()->exists()) {
                    $actions[] = 'revise_quote';
                }
            }
            if ($coordinate && $readyToSchedule) {
                $actions[] = 'schedule_visit';
            }
            if ($expert && $code === 'visit.physical_review' && $visit?->state === 'scheduled') {
                $actions[] = 'perform_visit';
            }
        }

        if (! $visit && $actions === []) {
            return null;
        }

        return [
            'id' => $visit ? (int) $visit->id : null, 'sequence_no' => $visit ? (int) $visit->sequence_no : null,
            'method' => $visit?->method, 'state' => $visit?->state, 'actions' => $actions,
            'run_version' => (int) $run->lock_version, 'step_version' => (int) ($step?->lock_version ?? 0),
            'scheduled_at' => $visit?->scheduled_at?->toIso8601String(), 'performed_at' => $visit?->performed_at?->toIso8601String(),
            'evidence_note' => $visit?->evidence_note, 'blocked' => (bool) $blocked,
            'ready_to_schedule' => (bool) $readyToSchedule,
            'report_pending' => $code === 'report.draft' && $run->definition->runtime_contract === OperationsRuntime::CONTRACT, 'base_rial' => (int) ($run->definition->policy_snapshot['visit_fee']['base_rial'] ?? 0),
            'can_adjust' => $coordinate && $this->access->isAllowed($actorId, 'appraisal.visits.quote.adjust', $case, $step),
            'quote' => $quote ? [
                'id' => (int) $quote->id, 'version_no' => $quote->version_no, 'base_rial' => $quote->base_rial, 'adjustments' => $quote->adjustments,
                'total_rial' => $quote->total_rial, 'billing_kind' => $quote->billing_kind, 'terms' => $quote->terms,
                'accepted_at' => $quote->accepted_at?->toIso8601String(),
            ] : null,
        ];
    }
}
