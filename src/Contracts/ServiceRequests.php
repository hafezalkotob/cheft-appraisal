<?php

namespace Cheft\Appraisal\Contracts;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Official follow-up and auction contracting are independent requests against one certificate. */
final class ServiceRequests
{
    public function __construct(private readonly CaseAccess $access) {}

    public function request(int $caseId, int $actorId, string $type, int $expectedRunVersion, int $expectedStepVersion, string $operationKey): ServiceRequest
    {
        Operations::key($operationKey);
        Validator::make(['type' => $type], ['type' => ['required', Rule::in(['official', 'auction'])]])->validate();
        $fingerprint = Operations::fingerprint([
            'operation' => 'service.request', 'case_id' => $caseId, 'actor_id' => $actorId, 'type' => $type,
        ]);

        return DB::transaction(function () use ($caseId, $actorId, $type, $expectedRunVersion, $expectedStepVersion, $operationKey, $fingerprint): ServiceRequest {
            [$case, $run, $step] = ContractWork::lock($caseId);
            $owner = User::find($actorId);
            if (! $this->access->owns($actorId, $case) || ! $owner || $owner->trashed() || $owner->isRestricted() || ! $owner->mobile_verified_at) {
                throw new AuthorizationException('An active verified applicant must request the service.');
            }
            $certificate = ContractWork::certificate($case, $run);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                $request = ServiceRequest::findOrFail($event->data['result']['request_id'] ?? null);
                $this->matchingRequest($request, $case, $certificate, $type, $actorId);

                return $request;
            }
            $existing = ServiceRequest::where('origin_case_id', $case->id)->where('certificate_id', $certificate->id)
                ->where('artwork_id', $case->artwork_id)->where('type', $type)->lockForUpdate()->first();
            if ($existing) {
                $this->matchingRequest($existing, $case, $certificate, $type, $actorId);
                Operations::record($case, $run, $step, $actorId, 'service.request.reused', $operationKey, $fingerprint,
                    ['request_id' => (int) $existing->id]);

                return $existing;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            ContractWork::ready($case, $run, $step, $type === 'official'
                ? ['result.choice', 'contract.draft', 'contract.customer_review', 'contract.ravi_signature'] : ['result.choice']);
            $followup = (int) ($run->definition->policy_snapshot[$type === 'official' ? 'official_followup_id' : 'contract_manager_id'] ?? 0);
            $this->responsible($case, $step, $followup, $type === 'official' ? ['appraisal.services.official.followup']
                : ['appraisal.contracts.prepare', 'appraisal.workflow.advance']);
            $request = ServiceRequest::create([
                'artwork_id' => $case->artwork_id, 'origin_case_id' => $case->id, 'certificate_id' => $certificate->id,
                'type' => $type, 'requested_by' => $actorId, 'followup_user_id' => $followup,
                'state' => $type === 'official' ? 'requested' : 'contracting',
                'request_key' => 'service:'.hash('sha256', $operationKey),
            ]);
            if ($type === 'official') {
                $this->official($case, $run, $request, $followup);
                Operations::bump($case, $run);
            } else {
                ContractWork::advance($case, $run, $step, $actorId, 'request_auction', $operationKey,
                    ['request_id' => (int) $request->id, 'certificate_id' => (int) $certificate->id], $followup);
            }
            Operations::record($case, $run, $step, $actorId, 'service.requested', $operationKey, $fingerprint,
                ['request_id' => (int) $request->id], ['type' => $type, 'certificate_id' => (int) $certificate->id]);

            return $request;
        }, 3);
    }

    private function matchingRequest(ServiceRequest $request, CaseFile $case, Certificate $certificate, string $type, int $actorId): void
    {
        if ((int) $request->origin_case_id !== (int) $case->id || (int) $request->artwork_id !== (int) $case->artwork_id
            || (int) $request->certificate_id !== (int) $certificate->id || $request->type !== $type || (int) $request->requested_by !== $actorId) {
            throw new DomainException('The recorded request does not match this applicant and certificate.');
        }
    }

    private function responsible(CaseFile $case, StepInstance $step, int $actorId, array $abilities): void
    {
        $user = User::find($actorId);
        if (! $user || $user->trashed() || $user->isRestricted() || $this->access->owns($actorId, $case)
            || ! $this->access->isAllowed($actorId, 'appraisal.cases.view', $case, $step)) {
            throw new DomainException('An active authorized service responsible person is required.');
        }
        foreach ($abilities as $ability) {
            if (! $this->access->isAllowed($actorId, $ability, $case, $step)) {
                throw new DomainException('The configured responsible person no longer has the service permission.');
            }
        }
    }

    private function official(CaseFile $case, WorkflowRun $main, ServiceRequest $request, int $followup): void
    {
        $definition = WorkflowStep::where('workflow_version_id', $main->workflow_version_id)->where('code', 'official.requested')->first();
        if (! $definition || $definition->scope !== 'official_followup' || $definition->handler_key !== 'ravi.official'
            || ($definition->policy['is_primary'] ?? true) !== false) {
            throw new DomainException('The pinned workflow must define the independent official follow-up step.');
        }
        $run = WorkflowRun::create([
            'case_id' => $case->id, 'service_request_id' => $request->id, 'workflow_version_id' => $main->workflow_version_id,
            'kind' => 'followup', 'lifecycle' => 'active', 'opened_at' => now(),
            'creation_key' => 'official-run:'.$request->id,
        ]);
        $step = StepInstance::create([
            'run_id' => $run->id, 'step_definition_id' => $definition->id, 'workflow_version_id' => $main->workflow_version_id,
            'assigned_to' => $followup, 'followup_user_id' => $followup, 'waiting_party' => 'staff',
            'state' => 'ready', 'entered_at' => now(), 'creation_key' => 'official-step:'.$request->id,
        ]);
        $run->forceFill(['primary_step_instance_id' => $step->id])->save();
        $request->forceFill(['fulfillment_run_id' => $run->id])->save();
    }
}
