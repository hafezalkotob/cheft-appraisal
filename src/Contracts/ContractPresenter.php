<?php

namespace Cheft\Appraisal\Contracts;

use App\Models\User;
use App\Services\Tickets;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Review\SignatureChallenges;
use DomainException;

/** Contract data is projected separately from technical review and applicant identity permissions. */
final class ContractPresenter
{
    public function __construct(private readonly CaseAccess $access) {}

    public function view(CaseFile $case, int $actorId): array
    {
        $empty = ['enabled' => false, 'requests' => [], 'choices' => [], 'versions' => [], 'draft' => null, 'signers' => []];
        $run = $case->mainRun;
        if (! $run || $run->definition->runtime_contract !== ContractRuntime::CONTRACT || ! $this->access->canView($actorId, $case)) {
            return $empty;
        }
        $owner = $this->access->owns($actorId, $case);
        $step = $run->primaryStep;
        $code = $step?->definition->code;
        $can = fn (string $ability): bool => ! $owner && $this->access->isAllowed($actorId, $ability, $case, $step)
            && $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step);
        $manager = ! $owner && ((int) ($run->definition->policy_snapshot['contract_manager_id'] ?? 0) === $actorId
            || $this->access->isAllowed($actorId, 'appraisal.cases.supervise', $case));
        $manager = $manager && ($can('appraisal.contracts.prepare') || $can('appraisal.contracts.offer') || $can('appraisal.contracts.capacity.verify'));
        $active = $run->lifecycle === 'active' && $step && in_array($step->state, ['ready', 'waiting', 'in_progress'], true)
            && ! Hold::where('run_id', $run->id)->whereNull('released_at')->where(fn ($q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists();
        $valid = false;
        if ($active && in_array($code, ['result.choice', 'contract.draft', 'contract.customer_review', 'contract.ravi_signature'], true)) {
            try {
                ContractWork::certificate($case, $run);
                $valid = true;
            } catch (DomainException) {
                // A stale or blocked certificate cannot offer new service actions.
            }
        }
        $requests = ServiceRequest::where('origin_case_id', $case->id)->orderBy('id')->get();
        $requestRows = $requests->filter(fn ($request): bool => $owner || $manager || (int) $request->followup_user_id === $actorId)->map(fn ($request): array => [
            'id' => (int) $request->id, 'type' => $request->type, 'state' => $request->state,
        ])->values()->all();
        $choices = [];
        if ($valid && $owner && $case->applicant?->mobile_verified_at) {
            if (! $requests->contains('type', 'official')) {
                $choices[] = 'official';
            }
            if ($code === 'result.choice' && ! $requests->contains('type', 'auction')) {
                $choices[] = 'auction';
            }
        }
        $contracts = ContractVersion::where('case_id', $case->id)->where('run_id', $run->id)->orderBy('version_no')->get();
        $latest = $contracts->last();
        $rows = [];
        $draft = null;
        foreach ($contracts as $contract) {
            $terms = $contract->terms_snapshot;
            $ravi = ! $owner && (int) ($terms['ravi_signer']['id'] ?? 0) === $actorId && $can('appraisal.contracts.sign');
            if (! $manager && (! $contract->offered_at || ! ($owner || $ravi))) {
                continue;
            }
            $isLatest = (int) $latest?->id === (int) $contract->id;
            $sign = $valid && $isLatest && (($owner && $code === 'contract.customer_review' && $contract->state === 'offered')
                || ($ravi && $code === 'contract.ravi_signature' && $contract->state === 'signed' && (int) $step->assigned_to === $actorId));
            $ticket = $contract->negotiationTicket;
            $ticketUrl = $ticket && app(Tickets::class)->canAccess(User::findOrFail($actorId), $ticket) ? route('tickets.show', $ticket) : null;
            $rows[] = ['id' => (int) $contract->id, 'version' => (int) $contract->version_no, 'state' => $contract->state,
                'body' => $contract->body, 'commercial' => $terms['commercial'] ?? [], 'offered_at' => $contract->offered_at?->toIso8601String(),
                'applicant_name' => $terms['applicant']['name'] ?? null, 'ravi_name' => $terms['ravi_signer']['name'] ?? null,
                'capacity' => $terms['applicant']['capacity'] ?? null, 'principal_name' => $terms['applicant']['principal_name'] ?? null,
                'certificate_number' => $terms['certificate']['number'] ?? $contract->certificate?->number,
                'signatures' => $contract->signatures()->orderBy('id')->get()->map(fn ($signature): array => ['party' => $signature->party, 'signed_at' => $signature->signed_at->toIso8601String()])->all(),
                'can_sign' => $sign, 'challenge' => $sign ? $this->challenge($contract, $actorId, $owner ? 'applicant' : 'ravi') : null,
                'can_revise' => $valid && $manager && $can('appraisal.contracts.prepare') && $isLatest && in_array($code, ['contract.customer_review', 'contract.ravi_signature'], true),
                'ticket_url' => $ticketUrl];
            if ($valid && $manager && $isLatest && $code === 'contract.draft' && $contract->state === 'draft') {
                $draft = ['id' => (int) $contract->id, 'document_token' => app(ContractService::class)->documentToken($contract),
                    'body' => $contract->body, 'commercial' => $terms['commercial'] ?? [], 'capacity' => $case->currentSubmission?->capacity,
                    'verification' => $terms['capacity_verification'] ?? null, 'can_edit' => $can('appraisal.contracts.prepare'),
                    'can_verify' => $can('appraisal.contracts.capacity.verify'), 'can_offer' => $can('appraisal.contracts.offer')];
            }
        }
        if ($valid && $manager && ! $latest && $code === 'contract.draft' && $can('appraisal.contracts.prepare')) {
            $draft = ['id' => null, 'document_token' => null, 'body' => '', 'commercial' => [], 'capacity' => $case->currentSubmission?->capacity,
                'verification' => null, 'can_edit' => true, 'can_verify' => false, 'can_offer' => false];
        }
        $signers = [];
        if ($draft && $draft['can_offer']) {
            $signers = $this->access->candidateUsers('appraisal.contracts.sign')->whereNotNull('mobile_verified_at')->get()->filter(fn (User $user): bool => (int) $user->id !== (int) $case->user_id
                && trim((string) $user->name) !== '' && $this->access->candidateAllowed($user, 'appraisal.contracts.sign', $case, $step)
                && $this->access->candidateAllowed($user, 'appraisal.cases.view', $case, $step)
                && $this->access->candidateAllowed($user, 'appraisal.workflow.advance', $case, $step))
                ->map(fn (User $user): array => ['id' => (int) $user->id, 'name' => $user->name])->values()->all();
        }

        return ['enabled' => true, 'choices' => $choices, 'requests' => $requestRows, 'versions' => $rows, 'draft' => $draft, 'signers' => $signers];
    }

    private function challenge(ContractVersion $contract, int $actorId, string $party): ?array
    {
        if (! app()->bound('request') || ! request()->hasSession()) {
            return null;
        }
        $challenge = SignatureChallenge::where('contract_id', $contract->id)->where('party', $party)->where('user_id', $actorId)
            ->where('session_hash', app(SignatureChallenges::class)->sessionHash(request()->session()->getId()))
            ->whereNull('used_at')->whereNull('superseded_at')->whereIn('delivery_state', ['sent', 'uncertain'])->where('expires_at', '>', now())->latest('created_at')->first();

        return $challenge ? ['id' => $challenge->id, 'expires_at' => $challenge->expires_at->toIso8601String()] : null;
    }
}
