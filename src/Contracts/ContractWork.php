<?php

namespace Cheft\Appraisal\Contracts;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Review\ResultService;
use Cheft\Appraisal\Review\ReviewWork;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

final class ContractWork
{
    public static function lock(int $caseId): array
    {
        return ReviewWork::lock($caseId);
    }

    public static function ready(CaseFile $case, WorkflowRun $run, StepInstance $step, array $codes): void
    {
        ReviewWork::active($case, $run, $step, $codes);
        if ($run->definition->runtime_contract !== ContractRuntime::CONTRACT) {
            throw new DomainException('The published contract workflow is required.');
        }
    }

    public static function staff(CaseFile $case, StepInstance $step, int $actorId, string $ability): void
    {
        ReviewWork::staff($case, $step, $actorId, $ability, false);
        if ($ability !== 'appraisal.contracts.sign'
            && (int) ($step->run->definition->policy_snapshot['contract_manager_id'] ?? 0) !== $actorId
            && ! app(CaseAccess::class)->isAllowed($actorId, 'appraisal.cases.supervise', $case, $step)) {
            throw new AuthorizationException('Contract preparation belongs to its configured manager or authorized supervision.');
        }
    }

    public static function certificate(CaseFile $case, WorkflowRun $run): Certificate
    {
        $certificate = Certificate::where('case_id', $case->id)->where('artwork_id', $case->artwork_id)->find($case->current_certificate_id);
        if (! $certificate || $certificate->status !== 'issued' || app(ResultService::class)->blockedIssuance($case, $run)
            || app(ResultService::class)->conflicts($run)) {
            throw new DomainException('A current uncontested certificate is required for this service.');
        }
        app(ResultService::class)->assertCertificate($certificate, $case, $run);

        return $certificate;
    }

    public static function advance(CaseFile $case, WorkflowRun $run, StepInstance $step, int $actorId, string $action, string $key, array $input, ?int $nextAssignee = null): Decision
    {
        $decision = Decision::create(['case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id,
            'actor_id' => $actorId, 'type' => 'contract.'.$action, 'reason' => $input['reason'] ?? $action, 'context' => $input,
            'decided_at' => now(), 'operation_key' => 'contract-decision:'.hash('sha256', $key)]);
        $manager = (int) $run->definition->policy_snapshot['contract_manager_id'];
        $assignee = $nextAssignee ?? $manager;
        app(WorkflowEngine::class)->transition($step->id, $action, $input + ['decision_id' => (int) $decision->id], $actorId,
            (int) $run->lock_version, (int) $step->lock_version, 'contract-transition:'.hash('sha256', $key),
            ['assigned_to' => $assignee, 'followup_user_id' => $manager, 'waiting_party' => $assignee === (int) $case->user_id ? 'applicant' : 'staff', 'mission_id' => null],
            app(CaseAccess::class)->owns($actorId, $case));
        $case->refresh();
        $run->refresh();

        return $decision;
    }

    public static function validate(ExecutionContext $context, string $action, array $input): void
    {
        $case = $context->case;
        $run = $context->run;
        $step = $context->step;
        $actor = $context->actorId;
        $decision = Decision::find($input['decision_id'] ?? null);
        if (! $decision || (int) $decision->case_id !== (int) $case->id || (int) $decision->run_id !== (int) $run->id
            || (int) $decision->step_instance_id !== (int) $step->id || (int) $decision->actor_id !== $actor || $decision->type !== 'contract.'.$action) {
            throw new DomainException('A matching recorded contract decision is required.');
        }
        $certificate = self::certificate($case, $run);
        if ($action === 'request_auction') {
            $request = ServiceRequest::where('origin_case_id', $case->id)->where('artwork_id', $case->artwork_id)->find($input['request_id'] ?? $input['service_request_id'] ?? null);
            if ($step->definition->code !== 'result.choice' || ! $request || $request->type !== 'auction' || $request->state !== 'contracting'
                || (int) $request->certificate_id !== (int) $certificate->id || (int) $request->requested_by !== $actor || $actor !== (int) $case->user_id) {
                throw new DomainException('The applicant must explicitly request auction cooperation against this certificate.');
            }

            return;
        }
        $contract = ContractVersion::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['contract_id'] ?? null);
        $request = $contract->serviceRequest;
        if ((int) $contract->certificate_id !== (int) $certificate->id || (int) $request->origin_case_id !== (int) $case->id
            || (int) $request->artwork_id !== (int) $case->artwork_id || $request->type !== 'auction'
            || (int) $contract->version_no !== (int) $request->contracts()->max('version_no')) {
            throw new DomainException('Only the latest version of this requested cooperation may advance.');
        }
        if ($action === 'revise_contract') {
            self::staff($case, $step, $actor, 'appraisal.contracts.prepare');
            if (! in_array($step->definition->code, ['contract.customer_review', 'contract.ravi_signature'], true)
                || $contract->state !== 'draft' || ! $contract->previous_version_id || $contract->previousVersion?->state !== 'superseded') {
                throw new DomainException('A new unsigned draft must replace the offered version.');
            }

            return;
        }
        $digest = app(ContractService::class)->documentToken($contract);
        if (! is_string($contract->content_digest) || ! hash_equals($contract->content_digest, $digest) || ! $contract->offered_at) {
            throw new DomainException('The offered document content must match its immutable digest.');
        }
        if ($action === 'offer_contract') {
            self::staff($case, $step, $actor, 'appraisal.contracts.offer');
            if ($step->definition->code !== 'contract.draft' || $contract->state !== 'offered' || $contract->signatures()->exists()) {
                throw new DomainException('Only an unsigned current draft can be offered.');
            }
        } elseif ($action === 'applicant_signed') {
            if ($step->definition->code !== 'contract.customer_review' || $actor !== (int) $case->user_id || $contract->state !== 'signed') {
                throw new DomainException('The applicant signature must match the current offer.');
            }
            self::signature($contract, 'applicant', $actor, $digest);
        } elseif ($action === 'ravi_signed') {
            $signer = (int) ($contract->terms_snapshot['ravi_signer']['id'] ?? 0);
            self::staff($case, $step, $actor, 'appraisal.contracts.sign');
            if ($step->definition->code !== 'contract.ravi_signature' || $actor !== $signer || $actor === (int) $case->user_id
                || $contract->state !== 'completed' || ($input['closure_reason'] ?? null) !== 'contract_completed') {
                throw new DomainException('The designated Ravi signer must complete the same version after the applicant.');
            }
            self::signature($contract, 'applicant', (int) $case->user_id, $digest);
            self::signature($contract, 'ravi', $signer, $digest);
        } else {
            throw new DomainException('Unsupported contract transition.');
        }
    }

    private static function signature(ContractVersion $contract, string $party, int $userId, string $digest): void
    {
        $signature = $contract->signatures()->where('party', $party)->first();
        if (! $signature || (int) $signature->user_id !== $userId || ! hash_equals($signature->content_digest, $digest)
            || ! $signature->challenge?->used_at || $signature->challenge->party !== $party || (int) $signature->challenge->contract_id !== (int) $contract->id
            || ! hash_equals($signature->challenge->content_digest, $digest)) {
            throw new DomainException('Both required signatures must attest this exact contract version.');
        }
    }
}
