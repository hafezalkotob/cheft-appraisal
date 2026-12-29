<?php

namespace Cheft\Appraisal\Intake;

use App\Contracts\TicketSourcePolicy;
use App\Events\TicketReplied;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Tickets;
use App\Support\TicketSourceRegistry;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;

/** Module relationships and work permissions; message storage and SMS belong to the core. */
final class CaseTickets implements TicketSourcePolicy
{
    public const SOURCE = 'appraisal-next';

    private const OPEN_STATES = ['ready', 'waiting', 'in_progress', 'suspended'];

    private bool $booted = false;

    public function __construct(
        private readonly CaseAccess $access,
        private readonly InformationService $information,
        private readonly Tickets $tickets,
    ) {}

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        app(TicketSourceRegistry::class)->register(self::SOURCE, self::class);
        Event::listen(TicketReplied::class, [$this, 'customerReplied']);
        $this->booted = true;
    }

    public function enforceAccess(): bool
    {
        return true;
    }

    public function anonymizeStaff(): bool
    {
        return true;
    }

    public function sourceManagedAssignment(): bool
    {
        return true;
    }

    public function open(int $caseId, int $originId, int $actorId, string $subject, string $body, bool $blocking, int $expectedRunVersion, string $operationKey): Ticket
    {
        Operations::key($operationKey);
        Validator::make(['subject' => $subject, 'body' => $body], [
            'subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:10000'],
        ])->validate();
        $fingerprint = Operations::fingerprint([
            'operation' => 'ticket.open', 'case_id' => $caseId, 'origin_id' => $originId,
            'actor_id' => $actorId, 'subject' => $subject, 'body' => $body, 'blocking' => $blocking,
        ]);

        return DB::transaction(function () use ($caseId, $originId, $actorId, $subject, $body, $blocking, $expectedRunVersion, $operationKey, $fingerprint): Ticket {
            [$case, $run, $origin] = Operations::lockStep($originId);
            if ((int) $case->id !== $caseId) {
                throw new DomainException('The ticket origin belongs to another case.');
            }
            $this->access->authorizeStaff($actorId, 'appraisal.cases.information.request', $case, $origin);
            if ($blocking) {
                $this->access->authorizeStaff($actorId, 'appraisal.cases.information.review', $case, $origin);
            }
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                $ticket = Ticket::query()->findOrFail($event->data['result']['ticket_id'] ?? null);
                if (! $this->matches($ticket, $case, $origin) || ! $this->canAccess(User::query()->findOrFail($actorId), $ticket)) {
                    throw new DomainException('The original ticket is no longer accessible from this work.');
                }

                return $ticket;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if ($run->lifecycle !== 'active' || (int) $run->primary_step_instance_id !== (int) $origin->id || ! $this->currentOrigin($origin)) {
                throw new DomainException('Tickets require the current active work origin.');
            }
            $owner = User::query()->findOrFail($case->user_id);
            $actor = User::query()->findOrFail($actorId);
            if ($owner->isRestricted() || $actor->id === $owner->id) {
                throw new DomainException('A linked staff request requires an active applicant and a different staff actor.');
            }
            $ticket = $this->tickets->open($owner, $actor, $subject, $body, self::SOURCE, (string) $case->id, [
                'case_id' => $case->id, 'origin_instance_id' => $origin->id,
                'kind' => $blocking ? 'information_request' : 'ordinary',
            ]);
            if ($blocking) {
                $this->information->openForTicket($originId, $ticket->id, $actorId, $expectedRunVersion, 'information:'.hash('sha256', $operationKey));
                $case->refresh();
                $run->refresh();
            } else {
                Operations::bump($case, $run);
            }
            Operations::record($case, $run, $origin, $actorId, 'ticket.opened', $operationKey, $fingerprint,
                ['ticket_id' => $ticket->id, 'run_id' => $run->id], ['blocking' => $blocking, 'origin_instance_id' => $origin->id]);

            return $ticket;
        }, 3);
    }

    public function canAccess(User $user, Ticket $ticket): bool
    {
        if ($user->trashed() || $user->isRestricted() || $ticket->source !== self::SOURCE) {
            return false;
        }
        $case = CaseFile::query()->find($ticket->reference);
        $origin = StepInstance::query()->find($ticket->context['origin_instance_id'] ?? null);
        if (! $case || ! $origin || ! $this->matches($ticket, $case, $origin)) {
            return false;
        }
        if ($this->access->owns((int) $user->id, $case)) {
            return true;
        }
        if (! $this->access->canView((int) $user->id, $case)) {
            return false;
        }
        if ($this->access->isAllowed((int) $user->id, 'appraisal.cases.supervise', $case, $origin)) {
            return true;
        }
        if (! $this->currentOrigin($origin)) {
            return false;
        }
        $run = WorkflowRun::query()->find($origin->run_id);
        if (! $run || ! in_array($run->lifecycle, ['active', 'paused'], true) || (int) $run->primary_step_instance_id !== (int) $origin->id) {
            return false;
        }
        $requester = (int) $ticket->messages()->oldest('id')->value('user_id');

        return in_array((int) $user->id, [(int) $origin->assigned_to, (int) $origin->followup_user_id, $requester], true);
    }

    public function resolved(Ticket $ticket, User $actor): void
    {
        abort_unless($this->canAccess($actor, $ticket), 403);
        if (($ticket->context['kind'] ?? null) === 'information_request') {
            $this->information->reviewFromTicket($ticket, $actor);

            return;
        }
        if (($ticket->context['kind'] ?? null) !== 'ordinary') {
            throw new DomainException('This ticket kind cannot be resolved by this adapter.');
        }
        $case = CaseFile::query()->findOrFail($ticket->reference);
        $origin = StepInstance::query()->findOrFail($ticket->context['origin_instance_id']);
        $this->access->authorizeStaff((int) $actor->id, 'appraisal.cases.information.review', $case, $origin);
        // Ordinary correspondence resolves only its core ticket; it releases no domain work.
    }

    public function url(Ticket $ticket, User $user): ?string
    {
        return $this->canAccess($user, $ticket) ? route('appraisal.intake.show', ['case' => (int) $ticket->reference]) : null;
    }

    public function customerReplied(TicketReplied $event): void
    {
        $ticket = Ticket::query()->find($event->ticketId);
        if (! $ticket || $ticket->source !== self::SOURCE || ($ticket->context['kind'] ?? null) !== 'information_request' || (int) $ticket->user_id !== $event->actorId) {
            return;
        }
        $message = TicketMessage::query()->find($event->messageId);
        if (! $message || (int) $message->ticket_id !== (int) $ticket->id || (int) $message->user_id !== $event->actorId || $message->is_internal) {
            return;
        }
        $this->information->customerReplied($message);
    }

    private function matches(Ticket $ticket, CaseFile $case, StepInstance $origin): bool
    {
        return $ticket->source === self::SOURCE && (string) $ticket->reference === (string) $case->id
            && (int) ($ticket->context['case_id'] ?? 0) === (int) $case->id
            && (int) ($ticket->context['origin_instance_id'] ?? 0) === (int) $origin->id
            && (int) $ticket->user_id === (int) $case->user_id
            && WorkflowRun::query()->whereKey($origin->run_id)->where('case_id', $case->id)->exists();
    }

    private function currentOrigin(StepInstance $origin): bool
    {
        if ($origin->ended_at !== null || ! in_array($origin->state, self::OPEN_STATES, true)) {
            return false;
        }
        if ($origin->mission_id !== null) {
            $mission = ReviewMission::query()->find($origin->mission_id);

            return $mission !== null && $mission->ended_at === null && ! in_array($mission->state, ['ended', 'completed', 'cancelled'], true);
        }

        return true;
    }
}
