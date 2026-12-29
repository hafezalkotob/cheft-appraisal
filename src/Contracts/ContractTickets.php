<?php

namespace Cheft\Appraisal\Contracts;

use App\Contracts\TicketSourcePolicy;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets;
use App\Support\TicketSourceRegistry;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** A negotiation is correspondence only: replies and resolution never modify contract authority. */
final class ContractTickets implements TicketSourcePolicy
{
    public const SOURCE = 'appraisal-contract';

    private bool $booted = false;

    public function __construct(private readonly CaseAccess $access, private readonly Tickets $tickets) {}

    public function boot(): void
    {
        if (! $this->booted) {
            app(TicketSourceRegistry::class)->register(self::SOURCE, self::class);
            $this->booted = true;
        }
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

    /** Called by offer inside its case-locked transaction, before the document becomes immutable. */
    public function prepareDraft(ContractVersion $draft, int $actorId): Ticket
    {
        if (DB::transactionLevel() < 1 || ! $draft->exists || $draft->state !== 'draft' || $draft->offered_at !== null) {
            throw new DomainException('The negotiation link must be prepared transactionally before offering the draft.');
        }
        [$case, $run, $step] = ContractWork::lock((int) $draft->case_id);
        ContractWork::ready($case, $run, $step, ['contract.draft']);
        $persisted = ContractVersion::where('case_id', $case->id)->lockForUpdate()->findOrFail($draft->id);
        if ($persisted->state !== 'draft' || $persisted->offered_at !== null) {
            throw new DomainException('An offered contract cannot receive a new negotiation link.');
        }
        $this->current($draft, $case, $run);
        $actor = User::findOrFail($actorId);
        if (! $this->staffAccess($actor, $case, $run, $draft, $step)) {
            throw new AuthorizationException('Only the authorized contract staff can prepare its negotiation.');
        }
        $ticket = $persisted->negotiation_ticket_id ? Ticket::findOrFail($persisted->negotiation_ticket_id) : $this->existing($draft);
        if ($ticket) {
            if (! $this->matches($ticket, $case, $run, $draft)) {
                throw new DomainException('The negotiation ticket is linked to different work.');
            }
        } else {
            $manager = User::findOrFail((int) ($run->definition->policy_snapshot['contract_manager_id'] ?? 0));
            if (! $this->staffAccess($manager, $case, $run, $draft, $step)) {
                throw new DomainException('An active authorized contract manager is required.');
            }
            $ticket = $this->tickets->open(User::findOrFail($case->user_id), $actor,
                __('appraisal::contracts.negotiation_subject', ['version' => $draft->version_no]),
                __('appraisal::contracts.negotiation_opened'), self::SOURCE, (string) $case->id, [
                    'kind' => 'contract_negotiation', 'case_id' => (int) $case->id, 'run_id' => (int) $run->id,
                    'contract_id' => (int) $draft->id, 'version_no' => (int) $draft->version_no,
                ]);
            $ticket->forceFill(['assigned_to' => (int) $manager->id])->save();
        }
        $draft->forceFill(['negotiation_ticket_id' => $ticket->id])->save();

        return $ticket;
    }

    /** Optional command API for a new comment; normal UI replies use the core ticket page. */
    public function open(int $caseId, int $contractId, int $actorId, int $expectedRunVersion, string $operationKey, string $subject, string $body): Ticket
    {
        Operations::key($operationKey);
        Validator::make(['subject' => $subject, 'body' => $body], [
            'subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:10000'],
        ])->validate();
        Validator::make(['comment' => $subject."\n\n".$body], ['comment' => ['string', 'max:10000']])->validate();
        $fingerprint = Operations::fingerprint([
            'operation' => 'contract.negotiation.comment', 'case_id' => $caseId, 'contract_id' => $contractId,
            'actor_id' => $actorId, 'subject' => $subject, 'body' => $body,
        ]);

        return DB::transaction(function () use ($caseId, $contractId, $actorId, $expectedRunVersion, $operationKey, $subject, $body, $fingerprint): Ticket {
            [$case, $run, $step] = ContractWork::lock($caseId);
            $contract = ContractVersion::where('case_id', $case->id)->lockForUpdate()->findOrFail($contractId);
            $actor = User::findOrFail($actorId);
            $ticket = $contract->negotiation_ticket_id ? Ticket::lockForUpdate()->findOrFail($contract->negotiation_ticket_id) : null;
            if (! $ticket || ! $this->canAccess($actor, $ticket)) {
                throw new AuthorizationException('The negotiation is outside your contract scope.');
            }
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                if ((int) ($event->data['result']['ticket_id'] ?? 0) !== (int) $ticket->id) {
                    throw new DomainException('The recorded operation belongs to another negotiation.');
                }

                return $ticket;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            ContractWork::ready($case, $run, $step, ['contract.customer_review', 'contract.ravi_signature']);
            $this->current($contract, $case, $run);
            if ($contract->offered_at === null || ! in_array($contract->state, ['offered', 'signed'], true)
                || ($step->definition->code === 'contract.ravi_signature' && ! Signature::where('contract_id', $contract->id)->where('party', 'applicant')->exists())
                || $ticket->status === 'resolved') {
                throw new DomainException('A new negotiation comment requires the current offered contract.');
            }
            // Subject remains the version's stable title; include the caller's topic in its comment.
            $this->tickets->reply($actor, $ticket, $subject."\n\n".$body);
            Operations::record($case, $run, $step, $actorId, 'contract.negotiation.commented', $operationKey, $fingerprint,
                ['ticket_id' => (int) $ticket->id, 'contract_id' => (int) $contract->id]);

            return $ticket->refresh();
        }, 3);
    }

    public function canAccess(User $user, Ticket $ticket): bool
    {
        if ($user->trashed() || $user->isRestricted() || $ticket->source !== self::SOURCE) {
            return false;
        }
        $contract = ContractVersion::find($ticket->context['contract_id'] ?? null);
        $case = CaseFile::find($ticket->reference);
        $run = $contract ? WorkflowRun::find($contract->run_id) : null;
        if (! $case || ! $contract || ! $run || $contract->offered_at === null || ! $this->matches($ticket, $case, $run, $contract)) {
            return false;
        }

        return $this->access->owns((int) $user->id, $case) || $this->staffAccess($user, $case, $run, $contract);
    }

    public function resolved(Ticket $ticket, User $actor): void
    {
        if ((int) $actor->id === (int) $ticket->user_id || ! $this->canAccess($actor, $ticket)) {
            throw new AuthorizationException('Only authorized contract staff can resolve its correspondence.');
        }
        // Core resolution is the only effect; contract state, signatures and workflow stay unchanged.
    }

    public function sourceExists(Ticket $ticket): bool
    {
        $contract = ContractVersion::find($ticket->context['contract_id'] ?? null);
        $case = CaseFile::find($ticket->reference);
        $run = $contract ? WorkflowRun::find($contract->run_id) : null;

        return $case && $contract && $run && $this->matches($ticket, $case, $run, $contract);
    }

    public function referenceLabel(Ticket $ticket): ?string
    {
        return $this->sourceExists($ticket)
            ? __('appraisal::contracts.negotiation_subject', ['version' => (int) $ticket->context['version_no']]) : null;
    }

    public function url(Ticket $ticket, User $user): ?string
    {
        return $this->canAccess($user, $ticket)
            ? route('appraisal.intake.show', ['case' => (int) $ticket->reference]).'#contract-version-'.(int) $ticket->context['contract_id'] : null;
    }

    private function existing(ContractVersion $contract): ?Ticket
    {
        return Ticket::where('source', self::SOURCE)->where('reference', (string) $contract->case_id)
            ->where('context->contract_id', (int) $contract->id)->where('context->version_no', (int) $contract->version_no)->first();
    }

    private function current(ContractVersion $contract, CaseFile $case, WorkflowRun $run): void
    {
        $certificate = ContractWork::certificate($case, $run);
        $request = ServiceRequest::findOrFail($contract->service_request_id);
        if ((int) $contract->case_id !== (int) $case->id || (int) $contract->run_id !== (int) $run->id
            || (int) $contract->certificate_id !== (int) $certificate->id || $request->type !== 'auction'
            || (int) $request->origin_case_id !== (int) $case->id || (int) $request->artwork_id !== (int) $case->artwork_id
            || (int) $request->certificate_id !== (int) $certificate->id
            || ContractVersion::where('service_request_id', $request->id)->where('version_no', '>', $contract->version_no)->exists()) {
            throw new DomainException('The negotiation must belong to the current auction contract and certificate.');
        }
    }

    private function matches(Ticket $ticket, CaseFile $case, WorkflowRun $run, ContractVersion $contract): bool
    {
        $request = ServiceRequest::find($contract->service_request_id);

        return $ticket->source === self::SOURCE && $request?->type === 'auction'
            && (string) $ticket->reference === (string) $case->id && (int) $ticket->user_id === (int) $case->user_id
            && (int) ($ticket->context['case_id'] ?? 0) === (int) $case->id && ($ticket->context['kind'] ?? null) === 'contract_negotiation'
            && (int) ($ticket->context['run_id'] ?? 0) === (int) $run->id && (int) $run->case_id === (int) $case->id
            && (int) ($ticket->context['contract_id'] ?? 0) === (int) $contract->id && (int) ($ticket->context['version_no'] ?? 0) === (int) $contract->version_no
            && (int) $contract->case_id === (int) $case->id && (int) $request->origin_case_id === (int) $case->id
            && (int) $request->artwork_id === (int) $case->artwork_id && (int) $request->certificate_id === (int) $contract->certificate_id;
    }

    private function staffAccess(User $user, CaseFile $case, WorkflowRun $run, ContractVersion $contract, ?StepInstance $step = null): bool
    {
        $id = (int) $user->id;
        if ($user->trashed() || $user->isRestricted() || $this->access->owns($id, $case)
            || ! $this->access->isAllowed($id, 'appraisal.cases.view', $case, $step)) {
            return false;
        }
        $prepare = $this->access->isAllowed($id, 'appraisal.contracts.prepare', $case, $step)
            || $this->access->isAllowed($id, 'appraisal.contracts.offer', $case, $step);

        return ($prepare && ((int) ($run->definition->policy_snapshot['contract_manager_id'] ?? 0) === $id
                || $this->access->isAllowed($id, 'appraisal.cases.supervise', $case, $step)))
            || ((int) ($contract->terms_snapshot['ravi_signer']['id'] ?? 0) === $id
                && $this->access->isAllowed($id, 'appraisal.contracts.sign', $case, $step));
    }
}
