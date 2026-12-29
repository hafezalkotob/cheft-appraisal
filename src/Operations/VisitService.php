<?php

namespace Cheft\Appraisal\Operations;

use App\Models\PaymentAttempt;
use App\Models\PaymentOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\Artwork;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\VisitQuote;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Visit facts and immutable offers; only an explicit human command advances the main run. */
final class VisitService
{
    public const ACTIONS = ['request_visit', 'choose_ravi', 'choose_onsite', 'offer_quote', 'accept_quote', 'revise_quote', 'schedule_visit', 'perform_visit'];

    private const SOURCE = [
        'request_visit' => ['technical.documents_review'],
        'choose_ravi' => ['visit.method_selection'], 'choose_onsite' => ['visit.method_selection'],
        'offer_quote' => ['visit.customer_quote'], 'accept_quote' => ['visit.customer_fee_due'],
        'revise_quote' => ['visit.customer_fee_due'],
        'schedule_visit' => ['visit.customer_fee_due', 'custody.awaiting_receipt', 'visit.scheduling'],
        'perform_visit' => ['visit.physical_review'],
    ];

    public function __construct(private readonly CaseAccess $access, private readonly WorkflowEngine $engine) {}

    public function act(int $caseId, int $actorId, string $action, array $input, int $expectedRunVersion, int $expectedStepVersion, string $operationKey): Visit
    {
        Operations::key($operationKey);
        if (! in_array($action, self::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => 'Unsupported visit action.']);
        }
        $allowed = match ($action) {
            'request_visit' => ['reason', 'coordinator_id'], 'offer_quote' => ['feasibility_note', 'base_rial', 'adjustments', 'billing_kind', 'terms'],
            'accept_quote' => ['quote_id'], 'revise_quote' => ['reason'], 'schedule_visit' => ['scheduled_at'],
            'perform_visit' => ['evidence_note', 'performed_at'], default => [],
        };
        if (array_diff(array_keys($input), $allowed)) {
            throw ValidationException::withMessages(['input' => 'Unknown visit fields are not accepted.']);
        }
        $fingerprint = Operations::fingerprint(['case_id' => $caseId, 'actor_id' => $actorId, 'action' => $action, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $actorId, $action, $input, $expectedRunVersion, $expectedStepVersion, $operationKey, $fingerprint): Visit {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            $run = WorkflowRun::where('case_id', $case->id)->lockForUpdate()->findOrFail($case->main_run_id);
            $step = $run->primary_step_instance_id ? StepInstance::where('run_id', $run->id)->lockForUpdate()->findOrFail($run->primary_step_instance_id) : null;
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                $visit = Visit::where('run_id', $run->id)->findOrFail($event->data['result']['visit_id'] ?? null);
                $this->authorize($case, $step, $visit->mission, $visit, $actorId, $action);

                return $visit;
            }
            if (! $step || $run->lifecycle !== 'active' || ! in_array($step->state, ['ready', 'waiting', 'in_progress'], true)
                || ! in_array($step->definition->code, self::SOURCE[$action], true)
                || ! in_array($run->definition->runtime_contract, ['ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true) || $this->blocked($run, $step)) {
                throw new DomainException('The current main work does not permit this visit action.');
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            $mission = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->lockForUpdate()->findOrFail($step->mission_id);
            $visit = Visit::where('mission_id', $mission->id)->orderByDesc('sequence_no')->lockForUpdate()->first();
            $this->authorize($case, $step, $mission, $visit, $actorId, $action);
            $this->validMission($case, $mission);
            $engineAction = $action;
            $reason = 'Visit coordination';
            $quote = null;

            if ($action === 'request_visit') {
                if ($visit && ! in_array($visit->state, ['performed', 'cancelled'], true)) {
                    throw new DomainException('This mission already has an unfinished visit.');
                }
                $reason = $this->text($input['reason'] ?? null, 'reason');
                $coordinatorId = $this->identifier($input['coordinator_id'] ?? $run->definition->policy_snapshot['coordinator_id'] ?? null, 'coordinator_id');
                $this->coordinator($case, $coordinatorId);
                $visit = Visit::create([
                    'mission_id' => $mission->id, 'run_id' => $run->id,
                    'sequence_no' => (int) Visit::where('mission_id', $mission->id)->max('sequence_no') + 1,
                    'method' => 'undecided', 'state' => 'requested', 'coordinator_id' => $coordinatorId,
                ]);
            } elseif ($action === 'choose_ravi' || $action === 'choose_onsite') {
                $this->state($visit, ['requested']);
                if ($visit->method !== 'undecided') {
                    throw new DomainException('A visit method has already been selected.');
                }
                $session = $action === 'choose_ravi' ? $this->heldSession($case) : null;
                $visit->forceFill([
                    'method' => $action === 'choose_ravi' ? 'ravi' : 'onsite',
                    'state' => $action === 'choose_ravi' ? ($session ? 'ready_to_schedule' : 'awaiting_receipt') : 'awaiting_quote',
                    'custody_session_id' => $session?->id,
                ])->save();
                if ($session) {
                    $engineAction = 'choose_ravi_held';
                }
            } elseif ($action === 'offer_quote') {
                $this->state($visit, ['awaiting_quote']);
                if ($visit->method !== 'onsite') {
                    throw new DomainException('Only an onsite visit needs a visit fee offer.');
                }
                $reason = $this->text($input['feasibility_note'] ?? null, 'feasibility_note');
                $quote = $this->offer($case, $run, $visit, $actorId, $input);
                $visit->forceFill(['state' => 'quote_offered'])->save();
            } elseif ($action === 'accept_quote') {
                $this->state($visit, ['quote_offered']);
                $quote = $this->currentQuote($visit, $this->identifier($input['quote_id'] ?? null, 'quote_id'));
                if ($quote->accepted_at !== null || $quote->accepted_by !== null) {
                    throw new DomainException('This quote has already been accepted.');
                }
                $quote->forceFill(['accepted_by' => $actorId, 'accepted_at' => now()])->save();
                if ($quote->billing_kind === 'included') {
                    $visit->forceFill(['state' => 'ready_to_schedule'])->save();
                    $engineAction = 'accept_included';
                } else {
                    $visit->forceFill(['state' => 'payment_due'])->save();
                    app(ChargeService::class)->prepareVisit((int) $quote->id, $actorId, 'visit:charge:'.hash('sha256', $operationKey));
                }
            } elseif ($action === 'revise_quote') {
                $this->state($visit, ['quote_offered']);
                $quote = $this->currentQuote($visit);
                if ($quote->accepted_at !== null || $quote->charges()->exists()) {
                    throw new DomainException('An accepted or financially linked quote cannot be replaced.');
                }
                $reason = $this->text($input['reason'] ?? null, 'reason');
                $visit->forceFill(['state' => 'awaiting_quote'])->save();
            } elseif ($action === 'schedule_visit') {
                $this->state($visit, ['ready_to_schedule', 'awaiting_receipt', 'payment_due']);
                if ($visit->method === 'ravi' && $visit->custody_session_id === null) {
                    $visit->forceFill(['custody_session_id' => $this->heldSession($case)?->id])->save();
                }
                $this->assertReady($case, $visit);
                $scheduled = $this->date($input['scheduled_at'] ?? null, 'scheduled_at');
                if ($scheduled->isPast()) {
                    throw ValidationException::withMessages(['scheduled_at' => 'Choose a future visit time.']);
                }
                $visit->forceFill(['state' => 'scheduled', 'scheduled_at' => $scheduled])->save();
            } elseif ($action === 'perform_visit') {
                $this->state($visit, ['scheduled']);
                $this->assertReady($case, $visit);
                $performed = $this->date($input['performed_at'] ?? null, 'performed_at');
                if ($performed->isFuture() || $performed->lt($visit->created_at)
                    || ($visit->method === 'ravi' && $performed->lt($visit->custodySession->received_at))) {
                    throw ValidationException::withMessages(['performed_at' => 'The actual visit time must be after its request and no later than now.']);
                }
                $reason = $this->text($input['evidence_note'] ?? null, 'evidence_note');
                $visit->forceFill(['state' => 'performed', 'performed_at' => $performed, 'evidence_note' => $reason])->save();
            }

            $decision = Decision::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id, 'actor_id' => $actorId,
                'type' => $engineAction, 'reason' => $reason, 'context' => ['visit_id' => (int) $visit->id, 'quote_id' => $quote?->id],
                'decided_at' => now(), 'operation_key' => 'visit:decision:'.hash('sha256', $operationKey),
            ]);
            $inputForEngine = ['visit_id' => (int) $visit->id, 'decision_id' => (int) $decision->id, 'quote_id' => $quote?->id];
            $owner = $this->access->owns($actorId, $case);
            $assignment = ['mission_id' => (int) $mission->id, 'followup_user_id' => (int) $mission->expert_id, 'assigned_to' => (int) $visit->coordinator_id, 'waiting_party' => 'staff'];
            if (in_array($engineAction, ['request_visit', 'offer_quote', 'accept_quote'], true)) {
                $assignment['waiting_party'] = 'applicant';
            } elseif (in_array($engineAction, ['schedule_visit', 'perform_visit'], true)) {
                $assignment['assigned_to'] = (int) $mission->expert_id;
                $assignment['waiting_party'] = 'expert';
            } else {
                $assignment['assigned_to'] = (int) $visit->coordinator_id;
            }
            $this->engine->transition((int) $step->id, $engineAction, $inputForEngine, $actorId, $expectedRunVersion, $expectedStepVersion,
                'visit:advance:'.hash('sha256', $operationKey), $assignment, $owner);
            Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'visit.action_recorded', $operationKey, $fingerprint,
                ['visit_id' => (int) $visit->id, 'quote_id' => $quote?->id, 'decision_id' => (int) $decision->id]);

            return $visit->refresh();
        }, 3);
    }

    /** The workflow handler calls this after facts and a matching decision have been written. */
    public function validateTransition(ExecutionContext $context, string $action, array $input): void
    {
        $visit = Visit::where('run_id', $context->run->id)->findOrFail($input['visit_id'] ?? null);
        $mission = $visit->mission;
        $this->validMission($context->case, $mission);
        if ((int) $context->step->mission_id !== (int) $mission->id) {
            throw new DomainException('The visit belongs to another technical mission.');
        }
        $domainAction = match ($action) {
            'choose_ravi_held' => 'choose_ravi', 'accept_included' => 'accept_quote', default => $action
        };
        if (! in_array($context->step->definition->code, self::SOURCE[$domainAction] ?? [], true)) {
            throw new DomainException('This step does not support that visit operation.');
        }
        $this->authorize($context->case, $context->step, $mission, $visit, $context->actorId, $domainAction);
        $decision = Decision::find($input['decision_id'] ?? null);
        if (! $decision || (int) $decision->case_id !== (int) $context->case->id || (int) $decision->run_id !== (int) $context->run->id
            || (int) $decision->step_instance_id !== (int) $context->step->id || (int) $decision->actor_id !== $context->actorId
            || $decision->type !== $action || (int) ($decision->context['visit_id'] ?? 0) !== (int) $visit->id
            || ($decision->context['quote_id'] ?? null) !== ($input['quote_id'] ?? null)) {
            throw new DomainException('A matching recorded visit decision is required.');
        }
        $expectedState = match ($action) {
            'request_visit' => 'requested', 'choose_ravi' => 'awaiting_receipt', 'choose_ravi_held', 'accept_included' => 'ready_to_schedule',
            'choose_onsite', 'revise_quote' => 'awaiting_quote', 'offer_quote' => 'quote_offered', 'accept_quote' => 'payment_due',
            'schedule_visit' => 'scheduled', 'perform_visit' => 'performed', default => null,
        };
        $this->state($visit, [$expectedState]);
        if (in_array($action, ['schedule_visit', 'perform_visit', 'choose_ravi_held', 'accept_included'], true)) {
            $this->assertReady($context->case, $visit);
        }
        if (in_array($action, ['offer_quote', 'accept_quote', 'accept_included'], true)) {
            $quote = $this->currentQuote($visit, (int) ($input['quote_id'] ?? 0));
            if ($action !== 'offer_quote' && ((int) $quote->accepted_by !== (int) $context->case->user_id || $quote->accepted_at === null)) {
                throw new DomainException('The current fee offer must be accepted by the applicant.');
            }
            if ($action === 'accept_quote' && ($quote->billing_kind !== 'payable' || ! $quote->charges()->where('payer_id', $context->case->user_id)->where('amount_rial', $quote->total_rial)->exists())) {
                throw new DomainException('A payable offer must have its matching charge.');
            }
        }
    }

    /** Called after a genuine core settlement; financial truth never advances or reopens main work. */
    public function confirmPayment(Charge $reference): bool
    {
        return DB::transaction(function () use ($reference): bool {
            [$case, $run] = Operations::lockRun((int) $reference->run_id);
            $charge = Charge::where('run_id', $run->id)->lockForUpdate()->findOrFail($reference->id);
            $quote = VisitQuote::find($charge->visit_quote_id);
            $visit = $quote ? Visit::where('run_id', $run->id)->lockForUpdate()->find($quote->visit_id) : null;
            if (! $visit || $run->lifecycle !== 'active' || (int) $case->main_run_id !== (int) $run->id || $visit->method !== 'onsite'
                || ! in_array($visit->state, ['payment_due', 'ready_to_schedule', 'scheduled', 'performed'], true)
                || (int) $this->currentQuote($visit)->id !== (int) $quote->id || ! $this->paid($case, $quote)) {
                return false;
            }
            $step = $run->primary_step_instance_id ? StepInstance::find($run->primary_step_instance_id) : null;
            if (! $step || (int) $step->mission_id !== (int) $visit->mission_id || $this->blocked($run, $step)
                || $visit->mission->ended_at !== null || ! in_array($step->definition->code, ['visit.customer_fee_due', 'visit.scheduling', 'visit.physical_review', 'report.draft'], true)) {
                return false;
            }
            if ($visit->state === 'payment_due') {
                $visit->forceFill(['state' => 'ready_to_schedule'])->save();
                Operations::bump($case, $run);
            }

            return true;
        }, 3);
    }

    /** Actual custody is independent of main lifecycle. This hook only links still-current coordination. */
    public function confirmReceipt(int $sessionId): bool
    {
        $reference = CustodySession::findOrFail($sessionId);
        $visits = Visit::where('state', 'awaiting_receipt')->where('method', 'ravi')->whereHas('mission.caseFile', fn (Builder $q) => $q->where('artwork_id', $reference->artwork_id))->pluck('id');
        $linked = false;
        foreach ($visits as $id) {
            $linked = DB::transaction(function () use ($id, $sessionId): bool {
                $reference = Visit::findOrFail($id);
                [$case, $run] = Operations::lockRun((int) $reference->run_id);
                $visit = Visit::where('run_id', $run->id)->lockForUpdate()->findOrFail($id);
                $step = $run->primary_step_instance_id ? StepInstance::find($run->primary_step_instance_id) : null;
                if ($run->lifecycle !== 'active' || (int) $case->main_run_id !== (int) $run->id || ! $step
                    || $step->definition->code !== 'custody.awaiting_receipt' || (int) $step->mission_id !== (int) $visit->mission_id
                    || $visit->mission->ended_at !== null || $this->blocked($run, $step) || $visit->state !== 'awaiting_receipt') {
                    return false;
                }
                $session = $this->heldSession($case, $sessionId);
                if (! $session) {
                    return false;
                }
                $visit->forceFill(['custody_session_id' => $session->id, 'state' => 'ready_to_schedule'])->save();
                Operations::bump($case, $run);

                return true;
            }, 3) || $linked;
        }

        return $linked;
    }

    private function offer(CaseFile $case, WorkflowRun $run, Visit $visit, int $actorId, array $input): VisitQuote
    {
        $policy = $run->definition->policy_snapshot['visit_fee'] ?? [];
        $base = $this->money($input['base_rial'] ?? null, 'base_rial');
        if (($policy['currency'] ?? null) !== 'IRR' || $base !== (int) ($policy['base_rial'] ?? 0) || $base < 1
            || ! is_string($policy['label'] ?? null) || trim($policy['label']) === '' || ! is_string($policy['version'] ?? null) || trim($policy['version']) === '') {
            throw ValidationException::withMessages(['base_rial' => 'Use the explicit tariff pinned to this workflow version.']);
        }
        $adjustments = $input['adjustments'] ?? [];
        if (! is_array($adjustments) || ! array_is_list($adjustments) || count($adjustments) > 20) {
            throw ValidationException::withMessages(['adjustments' => 'Use a bounded list of reasoned adjustments.']);
        }
        $total = $base;
        $normalized = [];
        foreach ($adjustments as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['amount_rial', 'reason'])) {
                throw ValidationException::withMessages(['adjustments' => 'Each adjustment needs an amount and reason.']);
            }
            $amount = $this->money($item['amount_rial'] ?? null, 'adjustments', true);
            if ($amount !== 0 && ! $this->access->isAllowed($actorId, 'appraisal.visits.quote.adjust', $case)) {
                throw new AuthorizationException('A separate permission is required to adjust visit fees.');
            }
            $total += $amount;
            if ($total < 0 || $total > 1_000_000_000_000) {
                throw ValidationException::withMessages(['adjustments' => 'The adjusted amount is outside the supported range.']);
            }
            $normalized[] = ['amount_rial' => $amount, 'reason' => $this->text($item['reason'] ?? null, 'adjustments')];
        }
        $kind = $input['billing_kind'] ?? null;
        if (! in_array($kind, ['included', 'payable'], true) || ($kind === 'included' ? $total !== 0 : $total < 1)) {
            throw ValidationException::withMessages(['billing_kind' => 'An included visit has zero payable total; a payable visit needs a positive amount.']);
        }
        $previous = VisitQuote::where('visit_id', $visit->id)->orderByDesc('version_no')->first();
        if ($previous && ($previous->accepted_at !== null || $previous->charges()->exists())) {
            throw new DomainException('An accepted or financially linked quote remains immutable.');
        }

        return VisitQuote::create([
            'visit_id' => $visit->id, 'version_no' => (int) ($previous?->version_no ?? 0) + 1,
            'base_rial' => $base, 'adjustments' => $normalized, 'total_rial' => $total, 'billing_kind' => $kind,
            'terms' => $this->text($input['terms'] ?? null, 'terms', 20000), 'created_by' => $actorId,
        ]);
    }

    private function authorize(CaseFile $case, ?StepInstance $step, ReviewMission $mission, ?Visit $visit, int $actorId, string $action): void
    {
        $account = User::find($actorId);
        if (! $account || $account->isRestricted()) {
            throw new AuthorizationException('An active account is required.');
        }
        if (in_array($action, ['choose_ravi', 'choose_onsite', 'accept_quote'], true)) {
            if (! $this->access->owns($actorId, $case) || ! $account->mobile || ! $account->mobile_verified_at) {
                throw new AuthorizationException('Only the verified applicant may select and accept visit terms.');
            }

            return;
        }
        $ability = in_array($action, ['request_visit', 'perform_visit'], true) ? 'appraisal.technical.review' : 'appraisal.visits.coordinate';
        $this->access->authorizeStaff($actorId, $ability, $case, $step);
        if (in_array($action, ['request_visit', 'perform_visit'], true) ? (int) $mission->expert_id !== $actorId : (! $visit || (int) $visit->coordinator_id !== $actorId)) {
            throw new AuthorizationException('This operation belongs to the assigned expert or visit coordinator.');
        }
    }

    private function coordinator(CaseFile $case, int $id): void
    {
        if ($id === (int) $case->user_id || ! $this->access->isAllowed($id, 'appraisal.visits.coordinate', $case)
            || ! $this->access->isAllowed($id, 'appraisal.cases.view', $case) || ! $this->access->isAllowed($id, 'appraisal.workflow.advance', $case)) {
            throw ValidationException::withMessages(['coordinator_id' => 'Choose an active authorized visit coordinator.']);
        }
    }

    private function validMission(CaseFile $case, ReviewMission $mission): void
    {
        if ((int) $mission->case_id !== (int) $case->id || (int) $mission->run_id !== (int) $case->main_run_id || $mission->ended_at !== null
            || ! in_array($mission->state, ['assigned', 'in_progress'], true) || (int) $mission->submission_id !== (int) $case->current_submission_id
            || (int) $mission->form_id !== (int) $case->expert_form_id || (int) $mission->category_id !== (int) $case->category_id
            || ! $this->access->isAllowed((int) $mission->expert_id, 'appraisal.technical.review', $case)
            || ! $this->access->isAllowed((int) $mission->expert_id, 'appraisal.cases.view', $case)) {
            throw new DomainException('An active technical mission pinned to this case evidence is required.');
        }
    }

    private function blocked(WorkflowRun $run, StepInstance $step): bool
    {
        return Hold::where('run_id', $run->id)->whereNull('released_at')->where(fn (Builder $q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists();
    }

    private function assertReady(CaseFile $case, Visit $visit): void
    {
        if ($visit->method === 'ravi') {
            if (! $this->heldSession($case, $visit->custody_session_id ? (int) $visit->custody_session_id : null)) {
                throw new DomainException('The same artwork must actually be held with an incoming receipt before an internal visit.');
            }

            return;
        }
        if ($visit->method !== 'onsite') {
            throw new DomainException('Choose a supported visit method.');
        }
        $quote = $this->currentQuote($visit);
        if ((int) $quote->accepted_by !== (int) $case->user_id || $quote->accepted_at === null
            || ! ($quote->billing_kind === 'included' && $quote->total_rial === 0) && ! $this->paid($case, $quote)) {
            throw new DomainException('The current accepted offer needs a genuine settlement or explicit included coverage.');
        }
    }

    private function paid(CaseFile $case, VisitQuote $quote): bool
    {
        if ($quote->billing_kind !== 'payable' || $quote->total_rial < 1 || $quote->accepted_at === null || (int) $quote->accepted_by !== (int) $case->user_id) {
            return false;
        }
        $charges = Charge::where('case_id', $case->id)->where('run_id', $case->main_run_id)->where('visit_quote_id', $quote->id)
            ->where('type', 'visit')->where('payer_id', $case->user_id)->where('amount_rial', $quote->total_rial)->where('state', 'paid')->whereNotNull('settled_order_id')->get();
        foreach ($charges as $charge) {
            $order = PaymentOrder::find($charge->settled_order_id);
            if ($order && $order->status === 'paid' && $order->paid_at !== null && (int) $order->user_id === (int) $case->user_id
                && $order->subtotal === $charge->amount_rial && $order->total === $charge->amount_rial && $order->credit === 0 && $order->tax === 0
                && ($order->details['currency'] ?? null) === 'IRR' && $order->purpose === 'appraisal_next_charge'
                && (int) ($order->details['charge_id'] ?? 0) === (int) $charge->id
                && (int) ($order->details['case_id'] ?? 0) === (int) $case->id
                && (int) ($order->details['visit_quote_id'] ?? 0) === (int) $quote->id
                && ($order->details['service'] ?? null) === 'visit'
                && ChargeOrder::where('charge_id', $charge->id)->where('payment_order_id', $order->id)->exists()
                && PaymentAttempt::where('payment_order_id', $order->id)->where('status', 'paid')->exists()
                && $charge->sourceInstance && (int) $charge->sourceInstance->mission_id === (int) $quote->visit->mission_id) {
                return true;
            }
        }

        return false;
    }

    private function heldSession(CaseFile $case, ?int $id = null): ?CustodySession
    {
        // Custody commands use the same artwork mutex, including when a prior case owns the receipt.
        $artwork = Artwork::query()->lockForUpdate()->findOrFail($case->artwork_id);
        $session = CustodySession::where('artwork_id', $case->artwork_id)->where('state', 'held')->whereNull('closed_at')
            ->whereKey($artwork->active_custody_session_id)->when($id !== null, fn (Builder $q) => $q->whereKey($id))->lockForUpdate()->first();
        if (! $session || $session->received_at === null || ! CustodyMovement::where('custody_session_id', $session->id)->where('kind', 'receipt')->exists()) {
            return null;
        }

        return $session;
    }

    private function currentQuote(Visit $visit, ?int $id = null): VisitQuote
    {
        $quote = VisitQuote::where('visit_id', $visit->id)->orderByDesc('version_no')->lockForUpdate()->first();
        if (! $quote || ($id !== null && (int) $quote->id !== $id)) {
            throw ValidationException::withMessages(['quote_id' => 'The quote changed; review and accept the current version.']);
        }

        return $quote;
    }

    private function state(?Visit $visit, array $states): void
    {
        if (! $visit || ! in_array($visit->state, $states, true)) {
            throw new DomainException('The visit does not permit this action from its current state.');
        }
    }

    private function text(mixed $value, string $field, int $max = 5000): string
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$field => 'A bounded, non-empty explanation is required.']);
        }

        return trim($value);
    }

    private function identifier(mixed $value, string $field): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value) || is_float($value)) {
            throw ValidationException::withMessages([$field => 'A positive integer identifier is required.']);
        }

        return $id;
    }

    private function money(mixed $value, string $field, bool $signed = false): int
    {
        if ((! is_int($value) && (! is_string($value) || ! preg_match($signed ? '/\A-?[0-9]{1,16}\z/' : '/\A[0-9]{1,16}\z/', $value)))
            || abs((int) $value) > 1_000_000_000_000 || (! $signed && (int) $value < 0)) {
            throw ValidationException::withMessages([$field => 'Use an integer amount in rial within the supported range.']);
        }

        return (int) $value;
    }

    private function date(mixed $value, string $field): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?([+-]\d{2}:\d{2}|Z)?\z/', $value)) {
            throw ValidationException::withMessages([$field => 'An explicit valid date and time is required.']);
        }
        try {
            $date = CarbonImmutable::parse($value);
            if ($date->format('Y-m-d H:i') !== str_replace('T', ' ', substr($value, 0, 16))) {
                throw new \InvalidArgumentException('Date normalization is not accepted.');
            }

            return $date;
        } catch (\Exception) {
            throw ValidationException::withMessages([$field => 'An explicit valid date and time is required.']);
        }
    }
}
