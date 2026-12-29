<?php

namespace Cheft\Appraisal\Contracts;

use App\Models\User;
use App\Support\MobileNumber;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Review\SignatureChallenges;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Versioned, manually prepared contracts; signatures attest the exact offered document. */
final class ContractService
{
    private const COMMERCIAL = ['reserve_price_rial', 'commission_percent', 'settlement_days', 'duration_days', 'special_terms'];

    public function __construct(private readonly CaseAccess $access) {}

    public function saveDraft(int $caseId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $key, array $input): ContractVersion
    {
        Operations::key($key);
        $this->fields($input, ['body', 'terms', 'contract_id', 'document_token']);
        $data = Validator::make($input, [
            'body' => ['present', 'string', 'max:100000'], 'terms' => ['sometimes', 'array'],
            'contract_id' => ['nullable', 'integer', 'min:1'], 'document_token' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ])->validate();
        $commercial = $this->commercial($data['terms'] ?? []);
        $fingerprint = $this->fingerprint('draft', $caseId, $actorId, $input);

        return DB::transaction(function () use ($caseId, $actorId, $expectedRunVersion, $expectedStepVersion, $key, $data, $commercial, $fingerprint): ContractVersion {
            [$case, $run, $step] = ContractWork::lock($caseId);
            ContractWork::staff($case, $step, $actorId, 'appraisal.contracts.prepare');
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return $this->recorded($case, $event->data['result']['contract_id'] ?? null);
            }
            ContractWork::ready($case, $run, $step, ['contract.draft']);
            $this->expect($run, $step, $expectedRunVersion, $expectedStepVersion);
            $certificate = ContractWork::certificate($case, $run);
            $request = $this->request($case, $certificate);
            $latest = $this->latest($case, $run, $request);
            if ($latest) {
                if (! isset($data['contract_id']) || (int) $data['contract_id'] !== (int) $latest->id) {
                    throw new DomainException('Use the current contract draft and its document token.');
                }
                $this->draft($latest);
                if (! isset($data['document_token']) || ! hash_equals($this->documentToken($latest), $data['document_token'])) {
                    throw ValidationException::withMessages(['document_token' => 'The contract changed; reload before saving.']);
                }
            } elseif (isset($data['contract_id']) || isset($data['document_token'])) {
                throw ValidationException::withMessages(['contract_id' => 'A current contract is required for this document token.']);
            }
            $contract = $latest ?? new ContractVersion([
                'case_id' => $case->id, 'run_id' => $run->id, 'service_request_id' => $request->id,
                'certificate_id' => $certificate->id, 'version_no' => 1, 'created_by' => $actorId,
            ]);
            // Documentary capacity verification must be deliberately renewed after any edit.
            $contract->forceFill(['body' => trim($data['body']), 'terms_snapshot' => ['schema' => 'ravi.contract.v1',
                'commercial' => array_key_exists('terms', $data) ? $commercial : ($latest?->terms_snapshot['commercial'] ?? [])], 'state' => 'draft'])->save();
            $this->saveDigest($contract);
            $request->forceFill(['state' => 'contracting'])->save();
            $this->bump($case, $run, $step);
            Operations::record($case, $run, $step, $actorId, 'contract.draft_saved', $key, $fingerprint, ['contract_id' => (int) $contract->id]);

            return $contract->refresh();
        }, 3);
    }

    public function verifyCapacity(int $caseId, int $contractId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $key, array $input): ContractVersion
    {
        Operations::key($key);
        $this->fields($input, ['capacity', 'principal_name', 'evidence_reference', 'note']);
        $data = Validator::make($input, [
            'capacity' => ['required', Rule::in(['owner', 'representative'])],
            'principal_name' => ['nullable', 'string', 'max:255', 'required_if:capacity,representative'],
            'evidence_reference' => ['required', 'string', 'max:2000'], 'note' => ['required', 'string', 'max:10000'],
        ])->validate();
        foreach (['principal_name', 'evidence_reference', 'note'] as $field) {
            $data[$field] = trim((string) ($data[$field] ?? ''));
        }
        if ($data['evidence_reference'] === '' || $data['note'] === '' || ($data['capacity'] === 'representative' && $data['principal_name'] === '')) {
            throw ValidationException::withMessages(['evidence_reference' => 'Recorded documentary evidence and its review note are required.']);
        }
        $fingerprint = $this->fingerprint('capacity', $caseId, $actorId, ['contract_id' => $contractId, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $contractId, $actorId, $expectedRunVersion, $expectedStepVersion, $key, $data, $fingerprint): ContractVersion {
            [$case, $run, $step] = ContractWork::lock($caseId);
            ContractWork::staff($case, $step, $actorId, 'appraisal.contracts.capacity.verify');
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return $this->recorded($case, $event->data['result']['contract_id'] ?? null);
            }
            ContractWork::ready($case, $run, $step, ['contract.draft']);
            $this->expect($run, $step, $expectedRunVersion, $expectedStepVersion);
            $contract = $this->current($case, $run, $contractId);
            $this->draft($contract);
            if ($this->declaredCapacity($case) !== $data['capacity']) {
                throw new DomainException('The verified capacity must match the current applicant declaration.');
            }
            $terms = $contract->terms_snapshot;
            $terms['capacity_verification'] = [
                'capacity' => $data['capacity'], 'applicant_id' => (int) $case->user_id,
                'principal_name' => $data['capacity'] === 'representative' ? $data['principal_name'] : null,
                'evidence_reference' => $data['evidence_reference'], 'note' => $data['note'],
                'verified_by' => $actorId, 'verified_at' => now()->toIso8601String(),
            ];
            $contract->forceFill(['terms_snapshot' => $terms])->save();
            $this->saveDigest($contract);
            $this->bump($case, $run, $step);
            Operations::record($case, $run, $step, $actorId, 'contract.capacity_verified', $key, $fingerprint, ['contract_id' => (int) $contract->id]);

            return $contract->refresh();
        }, 3);
    }

    public function offer(int $caseId, int $contractId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $key, int $raviSignerId): ContractVersion
    {
        Operations::key($key);
        $fingerprint = $this->fingerprint('offer', $caseId, $actorId, ['contract_id' => $contractId, 'ravi_signer_id' => $raviSignerId]);

        return DB::transaction(function () use ($caseId, $contractId, $actorId, $expectedRunVersion, $expectedStepVersion, $key, $raviSignerId, $fingerprint): ContractVersion {
            [$case, $run, $step] = ContractWork::lock($caseId);
            ContractWork::staff($case, $step, $actorId, 'appraisal.contracts.offer');
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return $this->recorded($case, $event->data['result']['contract_id'] ?? null);
            }
            ContractWork::ready($case, $run, $step, ['contract.draft']);
            $this->expect($run, $step, $expectedRunVersion, $expectedStepVersion);
            $contract = $this->current($case, $run, $contractId);
            $this->draft($contract);
            $this->complete($contract);
            $verification = $this->verification($case, $step, $contract);
            $applicant = $this->identity((int) $case->user_id);
            $ravi = $this->ravi($case, $step, $raviSignerId);
            $certificate = ContractWork::certificate($case, $run);
            app(ContractTickets::class)->prepareDraft($contract, $actorId);
            $terms = $contract->terms_snapshot;
            $terms['applicant'] = ['id' => (int) $applicant->id, 'name' => (string) $applicant->name,
                'mobile' => MobileNumber::normalize($applicant->mobile), 'capacity' => $verification['capacity'], 'principal_name' => $verification['principal_name']];
            $terms['ravi_signer'] = ['id' => (int) $ravi->id, 'name' => (string) $ravi->name, 'capacity' => 'ravi_representative'];
            $terms['certificate'] = $this->certificateSnapshot($certificate);
            $contract->forceFill(['terms_snapshot' => $terms])->save();
            $this->saveDigest($contract);
            $contract->forceFill(['state' => 'offered', 'offered_at' => now()])->save();
            ContractWork::advance($case, $run, $step, $actorId, 'offer_contract', $key,
                ['contract_id' => (int) $contract->id, 'reason' => 'Offer the prepared contract for applicant review.'], (int) $case->user_id);
            Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'contract.offered', $key, $fingerprint, ['contract_id' => (int) $contract->id]);

            return $contract->refresh();
        }, 3);
    }

    public function revise(int $caseId, int $contractId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $key, string $reason): ContractVersion
    {
        Operations::key($key);
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:10000']])->validate();
        $fingerprint = $this->fingerprint('revise', $caseId, $actorId, ['contract_id' => $contractId, 'reason' => $reason]);

        return DB::transaction(function () use ($caseId, $contractId, $actorId, $expectedRunVersion, $expectedStepVersion, $key, $reason, $fingerprint): ContractVersion {
            [$case, $run, $step] = ContractWork::lock($caseId);
            ContractWork::staff($case, $step, $actorId, 'appraisal.contracts.prepare');
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return $this->recorded($case, $event->data['result']['contract_id'] ?? null);
            }
            ContractWork::ready($case, $run, $step, ['contract.customer_review', 'contract.ravi_signature']);
            $this->expect($run, $step, $expectedRunVersion, $expectedStepVersion);
            $old = $this->current($case, $run, $contractId);
            if (! in_array($old->state, ['offered', 'signed'], true) || $old->offered_at === null
                || $old->signatures()->where('party', 'ravi')->exists()) {
                throw new DomainException('Only a current incomplete offered contract may be revised.');
            }
            $this->unchanged($old);
            $contract = ContractVersion::create([
                'case_id' => $case->id, 'run_id' => $run->id, 'service_request_id' => $old->service_request_id,
                'certificate_id' => $old->certificate_id, 'version_no' => (int) $old->version_no + 1,
                'previous_version_id' => $old->id, 'created_by' => $actorId, 'body' => $old->body,
                'terms_snapshot' => ['schema' => 'ravi.contract.v1', 'commercial' => $this->commercial($old->terms_snapshot['commercial'] ?? [])],
            ]);
            $this->saveDigest($contract);
            $old->forceFill(['state' => 'superseded'])->save();
            SignatureChallenge::where('contract_id', $old->id)->whereNull('used_at')->whereNull('superseded_at')->update(['superseded_at' => now()]);
            ContractWork::advance($case, $run, $step, $actorId, 'revise_contract', $key,
                ['contract_id' => (int) $contract->id, 'previous_contract_id' => (int) $old->id, 'reason' => $reason]);
            Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'contract.revised', $key, $fingerprint, ['contract_id' => (int) $contract->id]);

            return $contract->refresh();
        }, 3);
    }

    public function requestSignature(int $caseId, int $contractId, int $actorId, string $sessionId, int $expectedRunVersion, int $expectedStepVersion): SignatureChallenge
    {
        $party = $this->party($this->recorded(CaseFile::findOrFail($caseId), $contractId), $actorId);

        return app(SignatureChallenges::class)->request($caseId, 'contract_'.$party, $contractId, $actorId, $sessionId,
            function (CaseFile $case) use ($contractId, $actorId, $party, $expectedRunVersion, $expectedStepVersion): array {
                [$run, $step, $contract] = $this->prepare($case, $contractId, $actorId, $party);
                $this->expect($run, $step, $expectedRunVersion, $expectedStepVersion);

                return $this->attestation($run, $step, $contract, $party);
            });
    }

    public function sign(int $caseId, int $contractId, int $actorId, string $sessionId, string $challengeId, string $code, string $key): Signature
    {
        Operations::key($key);
        $challenges = app(SignatureChallenges::class);
        $fingerprint = $this->fingerprint('sign', $caseId, $actorId, ['contract_id' => $contractId, 'challenge_id' => $challengeId, 'session_hash' => $challenges->sessionHash($sessionId)]);
        $replay = DB::transaction(function () use ($caseId, $contractId, $actorId, $sessionId, $challengeId, $key, $fingerprint, $challenges): ?Signature {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            if (! ($event = Operations::replay($case, $key, $fingerprint))) {
                return null;
            }
            $contract = $this->recorded($case, $contractId);
            $party = $this->party($contract, $actorId);
            $this->authorizeParty($case, null, $contract, $actorId, $party);
            $signature = Signature::where('contract_id', $contract->id)->where('party', $party)->where('challenge_id', $challengeId)
                ->findOrFail($event->data['result']['signature_id'] ?? null);
            $challenges->authorizeReplay($signature, $actorId, $sessionId);
            $this->unchanged($contract);
            if (! in_array($contract->state, ['signed', 'completed', 'superseded'], true)
                || ! hash_equals((string) $signature->content_digest, $this->documentToken($contract))) {
                throw new DomainException('The finalized contract no longer matches its signature.');
            }

            return $signature;
        }, 3);
        if ($replay) {
            return $replay;
        }
        $party = $this->party($this->recorded(CaseFile::findOrFail($caseId), $contractId), $actorId);

        return $challenges->confirm($caseId, 'contract_'.$party, $contractId, $actorId, $sessionId, $challengeId, $code,
            function (CaseFile $case) use ($contractId, $actorId, $party): array {
                [$run, $step, $contract] = $this->prepare($case, $contractId, $actorId, $party);

                return $this->attestation($run, $step, $contract, $party);
            },
            function (Signature $signature) use ($caseId, $contractId, $actorId, $party, $key, $fingerprint): void {
                [$case, $run, $step] = ContractWork::lock($caseId);
                $contract = ContractVersion::where('case_id', $caseId)->lockForUpdate()->findOrFail($contractId);
                $contract->forceFill(['state' => $party === 'applicant' ? 'signed' : 'completed'])->save();
                if ($party === 'ravi') {
                    $contract->serviceRequest->forceFill(['state' => 'contract_completed'])->save();
                }
                ContractWork::advance($case, $run, $step, $actorId, $party === 'applicant' ? 'applicant_signed' : 'ravi_signed', $key,
                    ['contract_id' => (int) $contract->id, 'signature_id' => (int) $signature->id, 'reason' => 'Exact offered contract signed.',
                        ...($party === 'ravi' ? ['closure_reason' => 'contract_completed'] : [])],
                    $party === 'applicant' ? (int) $contract->terms_snapshot['ravi_signer']['id'] : null);
                Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'contract.'.$party.'_signed', $key, $fingerprint,
                    ['contract_id' => (int) $contract->id, 'signature_id' => (int) $signature->id]);
            });
    }

    /** State and timestamps are excluded: both parties sign the same immutable offered document. */
    public function documentToken(ContractVersion $contract): string
    {
        return Operations::fingerprint([
            'format' => 'ravi.contract.v1', 'contract_id' => (int) $contract->id, 'case_id' => (int) $contract->case_id,
            'run_id' => (int) $contract->run_id, 'service_request_id' => (int) $contract->service_request_id,
            'certificate_id' => (int) $contract->certificate_id, 'version_no' => (int) $contract->version_no,
            'previous_version_id' => $contract->previous_version_id === null ? null : (int) $contract->previous_version_id,
            'negotiation_ticket_id' => $contract->negotiation_ticket_id === null ? null : (int) $contract->negotiation_ticket_id,
            'created_by' => (int) $contract->created_by, 'body' => $contract->body, 'terms_snapshot' => $contract->terms_snapshot,
        ]);
    }

    private function prepare(CaseFile $case, int $contractId, int $actorId, string $party): array
    {
        [, $run, $step] = ContractWork::lock((int) $case->id);
        ContractWork::ready($case, $run, $step, [$party === 'applicant' ? 'contract.customer_review' : 'contract.ravi_signature']);
        $contract = $this->current($case, $run, $contractId);
        if ($contract->state !== ($party === 'applicant' ? 'offered' : 'signed') || $contract->offered_at === null) {
            throw new DomainException('The current contract is not awaiting this party signature.');
        }
        $this->complete($contract);
        $this->unchanged($contract);
        $this->verification($case, $step, $contract);
        $this->authorizeParty($case, $step, $contract, $actorId, $party);
        if ($contract->terms_snapshot['certificate'] !== $this->certificateSnapshot(ContractWork::certificate($case, $run))) {
            throw new DomainException('The offered certificate evidence is no longer current.');
        }
        if ($party === 'ravi') {
            $applicant = $contract->signatures()->where('party', 'applicant')->first();
            $challenge = $applicant?->challenge;
            if (! $applicant || (int) $applicant->user_id !== (int) $case->user_id
                || ! hash_equals((string) $applicant->content_digest, $this->documentToken($contract))
                || ($applicant->capacity_snapshot['signer'] ?? null) !== ($contract->terms_snapshot['applicant'] ?? null)
                || ! $challenge || $challenge->used_at === null || $challenge->superseded_at !== null
                || $challenge->purpose !== 'contract_applicant' || $challenge->party !== 'applicant'
                || (int) $challenge->contract_id !== (int) $contract->id || (int) $challenge->user_id !== (int) $case->user_id
                || ! in_array($challenge->delivery_state, ['sent', 'uncertain'], true)
                || ! hash_equals((string) $challenge->content_digest, $this->documentToken($contract))) {
                throw new DomainException('The exact contract must first have a matching applicant signature.');
            }
        }

        return [$run, $step, $contract];
    }

    private function current(CaseFile $case, WorkflowRun $run, int $contractId): ContractVersion
    {
        $certificate = ContractWork::certificate($case, $run);
        $request = $this->request($case, $certificate);
        $latest = $this->latest($case, $run, $request);
        if (! $latest || (int) $latest->id !== $contractId || (int) $latest->certificate_id !== (int) $certificate->id) {
            throw new DomainException('Only the latest version for the current auction request may be used.');
        }

        return $latest;
    }

    private function request(CaseFile $case, Certificate $certificate): ServiceRequest
    {
        $request = ServiceRequest::where('origin_case_id', $case->id)->where('artwork_id', $case->artwork_id)->where('type', 'auction')
            ->where('certificate_id', $certificate->id)->where('requested_by', $case->user_id)->orderByDesc('id')->lockForUpdate()->first();
        if (! $request || ! in_array($request->state, ['requested', 'contracting'], true) || $request->fulfillment_run_id !== null) {
            throw new DomainException('A current unfulfilled auction service request is required.');
        }

        return $request;
    }

    private function latest(CaseFile $case, WorkflowRun $run, ServiceRequest $request): ?ContractVersion
    {
        $latest = ContractVersion::where('service_request_id', $request->id)
            ->orderByDesc('version_no')->lockForUpdate()->first();
        if ($latest && ((int) $latest->case_id !== (int) $case->id || (int) $latest->run_id !== (int) $run->id)) {
            throw new DomainException('The latest contract belongs to different case work.');
        }

        return $latest;
    }

    private function draft(ContractVersion $contract): void
    {
        if ($contract->state !== 'draft' || $contract->offered_at !== null || $contract->signatures()->exists()) {
            throw new DomainException('Only the current unsigned contract draft may be edited.');
        }
    }

    private function verification(CaseFile $case, StepInstance $step, ContractVersion $contract): array
    {
        $proof = $contract->terms_snapshot['capacity_verification'] ?? null;
        if (! is_array($proof) || (int) ($proof['applicant_id'] ?? 0) !== (int) $case->user_id
            || ($proof['capacity'] ?? null) !== $this->declaredCapacity($case) || empty($proof['evidence_reference']) || empty($proof['note']) || empty($proof['verified_at'])
            || ($proof['capacity'] === 'representative' && empty($proof['principal_name']))
            || (int) ($proof['verified_by'] ?? 0) === (int) $case->user_id
            || ! $this->access->isAllowed((int) ($proof['verified_by'] ?? 0), 'appraisal.contracts.capacity.verify', $case, $step)
            || ! $this->access->isAllowed((int) ($proof['verified_by'] ?? 0), 'appraisal.cases.view', $case, $step)) {
            throw new DomainException('Current authorized documentary verification of applicant capacity is required.');
        }

        return $proof;
    }

    private function declaredCapacity(CaseFile $case): string
    {
        $submission = $case->currentSubmission;
        if (! $submission || $submission->state !== 'submitted' || $submission->submitted_at === null
            || (int) $submission->case_id !== (int) $case->id || ! in_array($submission->capacity, ['owner', 'representative'], true)) {
            throw new DomainException('A current submitted applicant declaration is required.');
        }

        return $submission->capacity;
    }

    private function party(ContractVersion $contract, int $actorId): string
    {
        if ((int) ($contract->terms_snapshot['applicant']['id'] ?? 0) === $actorId && (int) $contract->caseFile->user_id === $actorId) {
            return 'applicant';
        }
        if ((int) ($contract->terms_snapshot['ravi_signer']['id'] ?? 0) === $actorId && (int) $contract->caseFile->user_id !== $actorId) {
            return 'ravi';
        }
        throw new AuthorizationException('Only the exact offered contract parties may sign.');
    }

    private function authorizeParty(CaseFile $case, ?StepInstance $step, ContractVersion $contract, int $actorId, string $party): void
    {
        if ($this->party($contract, $actorId) !== $party) {
            throw new AuthorizationException;
        }
        $user = $party === 'applicant' ? $this->identity($actorId) : $this->ravi($case, $step, $actorId);
        $snapshot = $contract->terms_snapshot[$party === 'applicant' ? 'applicant' : 'ravi_signer'];
        if ((string) $user->name !== ($snapshot['name'] ?? null)
            || ($party === 'applicant' && (MobileNumber::normalize($user->mobile) !== ($snapshot['mobile'] ?? null)
                || $this->declaredCapacity($case) !== ($snapshot['capacity'] ?? null)))) {
            throw new DomainException('The offered party identity or declared capacity changed; revise the contract.');
        }
        if ($party === 'ravi' && $step !== null) {
            ContractWork::staff($case, $step, $actorId, 'appraisal.contracts.sign');
            if ((int) $step->assigned_to !== $actorId) {
                throw new AuthorizationException('Only the exact assigned Ravi representative may sign.');
            }
        }
    }

    private function identity(int $actorId): User
    {
        $user = User::withTrashed()->find($actorId);
        if (! $user || $user->trashed() || $user->isRestricted() || ! $user->mobile_verified_at || trim((string) $user->name) === '') {
            throw new AuthorizationException('An active named account with a verified mobile is required.');
        }
        try {
            MobileNumber::normalize((string) $user->mobile);
        } catch (InvalidArgumentException) {
            throw new AuthorizationException('A supported verified mobile is required.');
        }

        return $user;
    }

    private function ravi(CaseFile $case, ?StepInstance $step, int $actorId): User
    {
        $user = $this->identity($actorId);
        if ((int) $case->user_id === $actorId) {
            throw new AuthorizationException('The applicant cannot also be the Ravi representative.');
        }
        foreach (['appraisal.contracts.sign', 'appraisal.cases.view', 'appraisal.workflow.advance'] as $ability) {
            if (! $this->access->isAllowed($actorId, $ability, $case, $step)) {
                throw new AuthorizationException('The selected Ravi representative is not currently authorized.');
            }
        }

        return $user;
    }

    private function attestation(WorkflowRun $run, StepInstance $step, ContractVersion $contract, string $party): array
    {
        return ['digest' => $this->documentToken($contract), 'capacity' => [
            'run_id' => (int) $run->id, 'step_id' => (int) $step->id, 'contract_id' => (int) $contract->id,
            'version_no' => (int) $contract->version_no, 'party' => $party,
            'signer' => $contract->terms_snapshot[$party === 'applicant' ? 'applicant' : 'ravi_signer'],
            'capacity_verification' => $contract->terms_snapshot['capacity_verification'],
            'certificate' => $contract->terms_snapshot['certificate'],
        ]];
    }

    private function certificateSnapshot(Certificate $certificate): array
    {
        $content = array_intersect_key($certificate->attributesToArray(), array_flip([
            'id', 'case_id', 'artwork_id', 'version_no', 'number', 'report_id', 'minutes_id', 'result_snapshot', 'valuation_rial', 'replaces_id', 'issued_at',
        ]));

        return ['id' => (int) $certificate->id, 'number' => $certificate->number, 'digest' => Operations::fingerprint($content), 'valuation_rial' => $certificate->valuation_rial];
    }

    private function complete(ContractVersion $contract): void
    {
        Validator::make(['body' => trim($contract->body)], ['body' => ['required', 'string', 'max:100000']])->validate();
        if (($contract->terms_snapshot['schema'] ?? null) !== 'ravi.contract.v1') {
            throw new DomainException('The contract must use its recorded contract schema.');
        }
        $this->commercial($contract->terms_snapshot['commercial'] ?? []);
    }

    private function commercial(array $input): array
    {
        $this->fields($input, self::COMMERCIAL);
        $data = Validator::make($input, [
            'reserve_price_rial' => ['nullable', 'integer', 'between:0,1000000000000'],
            'commission_percent' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,4'],
            'settlement_days' => ['nullable', 'integer', 'between:0,3650'], 'duration_days' => ['nullable', 'integer', 'between:1,3650'],
            'special_terms' => ['nullable', 'string', 'max:20000'],
        ])->validate();
        foreach (['reserve_price_rial', 'settlement_days', 'duration_days'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        if (isset($data['commission_percent'])) {
            $data['commission_percent'] = (float) $data['commission_percent'];
        }
        if (isset($data['special_terms'])) {
            $data['special_terms'] = trim($data['special_terms']);
        }

        return $data;
    }

    private function fields(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed)) {
            throw ValidationException::withMessages(['input' => 'Unknown contract fields are not accepted.']);
        }
    }

    private function unchanged(ContractVersion $contract): void
    {
        if (! hash_equals((string) $contract->content_digest, $this->documentToken($contract))) {
            throw new DomainException('The offered document no longer matches its recorded digest.');
        }
    }

    private function saveDigest(ContractVersion $contract): void
    {
        $contract->forceFill(['content_digest' => $this->documentToken($contract)])->save();
    }

    private function expect(WorkflowRun $run, StepInstance $step, int $runVersion, int $stepVersion): void
    {
        Operations::expect($run->lock_version, $runVersion, 'run');
        Operations::expect($step->lock_version, $stepVersion, 'step');
    }

    private function bump(CaseFile $case, WorkflowRun $run, StepInstance $step): void
    {
        $step->forceFill(['lock_version' => (int) $step->lock_version + 1])->save();
        Operations::bump($case, $run);
    }

    private function recorded(CaseFile $case, mixed $contractId): ContractVersion
    {
        return ContractVersion::where('case_id', $case->id)->findOrFail($contractId);
    }

    private function fingerprint(string $command, int $caseId, int $actorId, array $input): string
    {
        return Operations::fingerprint(['command' => 'contract.'.$command, 'case_id' => $caseId, 'actor_id' => $actorId, 'input' => $input]);
    }
}
