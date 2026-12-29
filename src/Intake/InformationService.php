<?php

namespace Cheft\Appraisal\Intake;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\NotificationIntent;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Ticket writes belong to the core. This service only reconciles module-owned work. */
final class InformationService
{
    private const OPEN_STATES = ['ready', 'waiting', 'in_progress', 'suspended'];

    public function __construct(private readonly CaseAccess $access) {}

    /** Recovery for a committed reply whose after-commit listener was interrupted. */
    public function reconcile(): int
    {
        $count = 0;
        InformationRequest::query()->whereIn('state', ['awaiting_customer', 'response_review'])->chunkById(100, function ($requests) use (&$count): void {
            foreach ($requests as $request) {
                $ticket = Ticket::find($request->ticket_id);
                if ($ticket === null) {
                    continue;
                }
                $message = TicketMessage::where('ticket_id', $ticket->id)->where('user_id', $ticket->user_id)->where('is_internal', false)->latest('id')->first();
                if ($message) {
                    $this->customerReplied($message);
                    $count++;
                }
            }
        });

        return $count;
    }

    public function openForTicket(int $originId, int $ticketId, int $actorId, int $expectedRunVersion, string $operationKey): InformationRequest
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'information.open', 'origin_id' => $originId, 'ticket_id' => $ticketId, 'actor_id' => $actorId]);

        return DB::transaction(function () use ($originId, $ticketId, $actorId, $expectedRunVersion, $operationKey, $fingerprint): InformationRequest {
            [$case, $run, $origin] = Operations::lockStep($originId);
            $this->access->authorizeStaff($actorId, 'appraisal.cases.information.request', $case, $origin);
            $ticket = Ticket::query()->findOrFail($ticketId);
            $this->assertTicket($ticket, $case, $origin);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return $this->replayedInformation($event->data['result']['information_request_id'] ?? null, $run, $origin, $ticketId);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if (! $this->originIsCurrent($run, $origin) || $run->lifecycle !== 'active') {
                throw new DomainException('Information can only be requested for current active work.');
            }
            if ($ticket->status === 'resolved' || (int) $ticket->assigned_to !== $actorId) {
                throw new DomainException('The information ticket must be open and assigned to its requester.');
            }
            if (InformationRequest::query()->where('ticket_id', $ticketId)->exists()) {
                throw new DomainException('This ticket already belongs to an information request.');
            }
            $definitions = $this->definitions($run);
            $hold = Hold::create([
                'run_id' => $run->id, 'origin_instance_id' => $origin->id,
                'created_by' => $actorId, 'kind' => 'information', 'scope' => 'main_service',
                'reason' => 'Information request for ticket '.$ticket->id, 'opened_at' => now(),
            ]);
            $information = InformationRequest::create([
                'run_id' => $run->id, 'origin_instance_id' => $origin->id, 'mission_id' => $origin->mission_id,
                'ticket_id' => $ticket->id, 'requested_by' => $actorId, 'hold_id' => $hold->id, 'state' => 'awaiting_customer',
            ]);
            $side = $this->createSide($information, $run, $origin, $definitions['info.awaiting_customer'], 'applicant', $case->user_id, $operationKey);
            Operations::bump($case, $run);
            Operations::record($case, $run, $side, $actorId, 'information.opened', $operationKey, $fingerprint,
                ['information_request_id' => $information->id, 'hold_id' => $hold->id, 'side_instance_id' => $side->id], ['ticket_id' => $ticket->id, 'origin_instance_id' => $origin->id]);

            return $information;
        }, 3);
    }

    /** Call after a core message commit; callers may also replay this reconciliation. */
    public function customerReplied(TicketMessage $message): void
    {
        if (! $message->exists || $message->is_internal) {
            return;
        }
        $reference = InformationRequest::query()->where('ticket_id', $message->ticket_id)->first();
        if ($reference === null) {
            return;
        }

        DB::transaction(function () use ($reference, $message): void {
            [$case, $run, $origin] = Operations::lockStep((int) $reference->origin_instance_id);
            $information = InformationRequest::query()->lockForUpdate()->findOrFail($reference->id);
            $this->assertInformation($information, $run, $origin);
            $ticket = Ticket::query()->findOrFail($information->ticket_id);
            $this->assertTicket($ticket, $case, $origin);
            $persistedMessage = TicketMessage::query()->findOrFail($message->id);
            if ((int) $persistedMessage->ticket_id !== (int) $ticket->id || (int) $persistedMessage->user_id !== (int) $case->user_id || $persistedMessage->is_internal) {
                return;
            }
            $key = 'information:reply:'.$persistedMessage->id;
            $fingerprint = Operations::fingerprint(['operation' => 'information.reply', 'information_request_id' => $information->id, 'message_id' => $persistedMessage->id]);
            if (Operations::replay($case, $key, $fingerprint)) {
                return;
            }
            if ($persistedMessage->id <= (int) $information->last_reviewed_message_id) {
                return;
            }
            $hold = Hold::query()->lockForUpdate()->findOrFail($information->hold_id);
            $current = $this->originIsCurrent($run, $origin) && in_array($run->lifecycle, ['active', 'paused'], true)
                && $hold->released_at === null && in_array($information->state, ['awaiting_customer', 'response_review'], true);
            if (! $current) {
                Operations::record($case, $run, $origin, (int) $case->user_id, 'information.late_reply_recorded', $key, $fingerprint,
                    ['information_request_id' => $information->id, 'message_id' => $persistedMessage->id]);

                return;
            }

            $sides = $this->sideInstances($information, $origin);
            $review = $sides->first(fn (StepInstance $side): bool => $side->definition->code === 'info.response_review');
            if ($information->state !== 'response_review' || $review === null) {
                $this->completeSides($sides, 'customer_replied');
                $definitions = $this->definitions($run);
                $review = $this->createSide($information, $run, $origin, $definitions['info.response_review'], 'staff', (int) $information->requested_by, $key);
            }
            $information->state = 'response_review';
            $information->save();
            Operations::bump($case, $run);
            Operations::record($case, $run, $review, (int) $case->user_id, 'information.customer_replied', $key, $fingerprint,
                ['information_request_id' => $information->id, 'message_id' => $persistedMessage->id, 'side_instance_id' => $review->id]);
        }, 3);
    }

    public function review(int $infoId, int $actorId, bool $sufficient, int $lastMessageId, int $expectedRunVersion, string $operationKey): InformationRequest
    {
        Operations::key($operationKey);
        $fingerprint = Operations::fingerprint(['operation' => 'information.review', 'information_request_id' => $infoId, 'actor_id' => $actorId, 'sufficient' => $sufficient, 'message_id' => $lastMessageId]);

        return DB::transaction(function () use ($infoId, $actorId, $sufficient, $lastMessageId, $expectedRunVersion, $operationKey, $fingerprint): InformationRequest {
            $reference = InformationRequest::query()->findOrFail($infoId);
            [$case, $run, $origin] = Operations::lockStep((int) $reference->origin_instance_id);
            $information = InformationRequest::query()->lockForUpdate()->findOrFail($infoId);
            $this->assertInformation($information, $run, $origin);
            $this->access->authorizeStaff($actorId, 'appraisal.cases.information.review', $case, $origin);
            if ((int) $information->requested_by !== $actorId) {
                throw new DomainException('Only the information requester may assess the response.');
            }
            $ticket = Ticket::query()->findOrFail($information->ticket_id);
            $this->assertTicket($ticket, $case, $origin);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                return $this->replayedInformation($event->data['result']['information_request_id'] ?? null, $run, $origin, (int) $ticket->id);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if (! $this->originIsCurrent($run, $origin) || ! in_array($run->lifecycle, ['active', 'paused'], true)) {
                throw new DomainException('A response cannot resume work whose origin has ended.');
            }
            if (! in_array($information->state, ['awaiting_customer', 'response_review'], true)) {
                throw new DomainException('This information request is no longer reviewable.');
            }
            $message = $this->latestOwnerMessage($ticket, $case);
            if ($message === null || (int) $message->id !== $lastMessageId || $lastMessageId <= (int) $information->last_reviewed_message_id) {
                throw new DomainException('Review the latest unreviewed public applicant response.');
            }
            $hold = Hold::query()->lockForUpdate()->findOrFail($information->hold_id);
            if ((int) $hold->run_id !== (int) $run->id || (int) $hold->origin_instance_id !== (int) $origin->id || $hold->scope !== 'main_service' || $hold->released_at !== null) {
                throw new DomainException('The information hold is inconsistent or already released.');
            }
            $sides = $this->sideInstances($information, $origin);
            $this->completeSides($sides, $sufficient ? 'response_sufficient' : 'response_insufficient');
            $information->last_reviewed_message_id = $message->id;
            if ($sufficient) {
                $information->state = 'resolved';
                $information->resolved_at = now();
                $hold->released_by = $actorId;
                $hold->released_at = now();
                $hold->save();
            } else {
                $definitions = $this->definitions($run);
                $this->createSide($information, $run, $origin, $definitions['info.awaiting_customer'], 'applicant', (int) $case->user_id, $operationKey);
                $information->state = 'awaiting_customer';
            }
            $information->save();
            Operations::bump($case, $run);
            Operations::record($case, $run, $origin, $actorId, $sufficient ? 'information.resolved' : 'information.response_insufficient', $operationKey, $fingerprint,
                ['information_request_id' => $information->id, 'message_id' => $message->id, 'hold_id' => $hold->id]);

            return $information;
        }, 3);
    }

    /** Core resolve already holds the ticket lock; never acquire it again here. */
    public function reviewFromTicket(Ticket $ticket, User $actor): void
    {
        $information = InformationRequest::query()->where('ticket_id', $ticket->id)->first();
        if ($information === null) {
            throw new DomainException('This ticket has no linked information request.');
        }
        $run = WorkflowRun::query()->findOrFail($information->run_id);
        $case = CaseFile::query()->findOrFail($run->case_id);
        $message = $this->latestOwnerMessage($ticket, $case);
        if ($message === null) {
            throw new DomainException('An applicant response is required before resolving information.');
        }
        $this->review((int) $information->id, (int) $actor->id, true, (int) $message->id, (int) $run->lock_version, 'information:ticket-resolve:'.$ticket->id.':'.$message->id);
    }

    private function assertTicket(Ticket $ticket, CaseFile $case, StepInstance $origin): void
    {
        if ($ticket->source !== 'appraisal-next' || (string) $ticket->reference !== (string) $case->id || (int) $ticket->user_id !== (int) $case->user_id
            || (isset($ticket->context['origin_instance_id']) && (int) $ticket->context['origin_instance_id'] !== (int) $origin->id)) {
            throw new DomainException('The information ticket must belong to this applicant, case and origin.');
        }
    }

    private function assertInformation(InformationRequest $information, WorkflowRun $run, StepInstance $origin): void
    {
        if ((int) $information->run_id !== (int) $run->id || (int) $information->origin_instance_id !== (int) $origin->id || (int) $information->mission_id !== (int) $origin->mission_id) {
            throw new DomainException('Information must preserve its execution, origin and mission.');
        }
    }

    private function originIsCurrent(WorkflowRun $run, StepInstance $origin): bool
    {
        return (int) $run->primary_step_instance_id === (int) $origin->id
            && in_array($origin->state, self::OPEN_STATES, true) && $origin->ended_at === null;
    }

    private function latestOwnerMessage(Ticket $ticket, CaseFile $case): ?TicketMessage
    {
        return TicketMessage::query()->where('ticket_id', $ticket->id)->where('user_id', $case->user_id)
            ->where('is_internal', false)->orderByDesc('id')->first();
    }

    /** @return array<string, WorkflowStep> */
    private function definitions(WorkflowRun $run): array
    {
        $version = WorkflowVersion::query()->findOrFail($run->workflow_version_id);
        if ($version->state !== 'published' || $version->published_at === null || ! in_array($version->runtime_contract, ['ravi.intake.v1', 'ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true)) {
            throw new DomainException('Information work requires the pinned published intake runtime.');
        }
        $result = [];
        foreach (['info.awaiting_customer', 'info.response_review'] as $code) {
            $definition = WorkflowStep::query()->where('workflow_version_id', $run->workflow_version_id)->where('code', $code)->first();
            if ($definition === null || $definition->scope !== 'information' || ($definition->policy['is_primary'] ?? null) !== false
                || $definition->handler_key !== 'ravi.information' || (int) $definition->handler_version !== 1) {
                throw new DomainException('The pinned workflow must provide explicit non-primary information steps.');
            }
            $result[$code] = $definition;
        }

        return $result;
    }

    private function createSide(InformationRequest $information, WorkflowRun $run, StepInstance $origin, WorkflowStep $definition, string $waitingParty, int $assignedTo, string $operationKey): StepInstance
    {
        return StepInstance::create([
            'run_id' => $run->id, 'step_definition_id' => $definition->id, 'workflow_version_id' => $run->workflow_version_id,
            'origin_instance_id' => $origin->id, 'parent_instance_id' => $origin->id, 'mission_id' => $origin->mission_id,
            'assigned_to' => $assignedTo, 'followup_user_id' => $information->requested_by, 'waiting_party' => $waitingParty,
            'state' => $waitingParty === 'applicant' ? 'waiting' : 'ready', 'entered_at' => now(), 'lock_version' => 0,
            'creation_key' => 'info:'.hash('sha256', $operationKey.':'.$definition->code),
            'result' => ['information_request_id' => $information->id, 'ticket_id' => $information->ticket_id],
        ]);
    }

    private function sideInstances(InformationRequest $information, StepInstance $origin): Collection
    {
        return StepInstance::query()->where('run_id', $information->run_id)->where('parent_instance_id', $origin->id)
            ->whereIn('state', self::OPEN_STATES)->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (StepInstance $side): bool => (int) ($side->result['information_request_id'] ?? 0) === (int) $information->id);
    }

    private function completeSides(Collection $sides, string $reason): void
    {
        foreach ($sides as $side) {
            $side->state = 'completed';
            $side->ended_at = now();
            $side->result = array_merge($side->result ?? [], ['completion_reason' => $reason]);
            $side->lock_version = (int) $side->lock_version + 1;
            $side->save();
        }
        NotificationIntent::query()->whereIn('step_instance_id', $sides->pluck('id'))->where('rule_key', 'like', 'reminder.%')
            ->where('state', 'pending')->whereNull('sms_log_id')->update(['state' => 'cancelled']);
    }

    private function replayedInformation(mixed $id, WorkflowRun $run, StepInstance $origin, int $ticketId): InformationRequest
    {
        if (! is_int($id)) {
            throw new DomainException('The recorded operation has no information result.');
        }
        $information = InformationRequest::query()->lockForUpdate()->findOrFail($id);
        $this->assertInformation($information, $run, $origin);
        if ((int) $information->ticket_id !== $ticketId) {
            throw new DomainException('The recorded information result belongs to another ticket.');
        }

        return $information;
    }
}
