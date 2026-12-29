<?php

namespace Cheft\Appraisal\Operations;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\NotificationIntent;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Review is isolated work: the original step, assignment and other holds remain intact. */
final class WithdrawalService
{
    public function __construct(private readonly CaseAccess $access, private readonly ChargeService $charges) {}

    public function request(int $caseId, int $actorId, int $expectedRunVersion, string $key, string $reason): ActionRequest
    {
        Operations::key($key);
        $reason = $this->reason($reason);
        $fingerprint = Operations::fingerprint(['operation' => 'withdrawal.request', 'case_id' => $caseId, 'actor_id' => $actorId, 'reason' => $reason]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedRunVersion, $key, $reason, $fingerprint): ActionRequest {
            $reference = CaseFile::findOrFail($caseId);
            if ($reference->main_run_id === null) {
                throw new DomainException('A submitted active service is required.');
            }
            [$case, $run] = Operations::lockRun((int) $reference->main_run_id);
            $user = User::find($actorId);
            if (! $this->access->owns($actorId, $case) || ! $user || $user->isRestricted() || ! $user->mobile_verified_at) {
                throw new AuthorizationException;
            }
            if ($event = Operations::replay($case, $key, $fingerprint)) {
                return ActionRequest::findOrFail($event->data['result']['request_id']);
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if (! in_array($run->lifecycle, ['active', 'paused'], true) || ! in_array($run->definition->runtime_contract, [OperationsRuntime::CONTRACT, 'ravi.review.v1', 'ravi.contract.v1'], true)) {
                throw new DomainException('This execution cannot enter withdrawal review.');
            }
            if (ActionRequest::where('run_id', $run->id)->where('type', 'withdrawal')->where('state', 'open')->exists()) {
                throw new DomainException('There is already an open withdrawal request.');
            }
            $origin = $run->primaryStep()->lockForUpdate()->firstOrFail();
            $supervisor = (int) $case->supervisor_id;
            if (! $this->access->isAllowed($supervisor, 'appraisal.cases.withdrawal.review', $case) || ! $this->access->isAllowed($supervisor, 'appraisal.cases.view', $case)) {
                throw ValidationException::withMessages(['supervisor' => 'Configure an authorized withdrawal reviewer.']);
            }
            $request = ActionRequest::create(['case_id' => $case->id, 'run_id' => $run->id, 'origin_instance_id' => $origin->id,
                'requested_by' => $actorId, 'type' => 'withdrawal', 'reason' => $reason, 'state' => 'open', 'request_key' => 'withdrawal:'.hash('sha256', $key)]);
            Hold::create(['run_id' => $run->id, 'created_by' => $actorId, 'source_request_id' => $request->id,
                'kind' => 'withdrawal', 'scope' => 'main_service', 'reason' => $reason, 'opened_at' => now()]);
            $definition = WorkflowStep::where('workflow_version_id', $run->workflow_version_id)->where('code', 'withdrawal.review')->firstOrFail();
            StepInstance::create(['run_id' => $run->id, 'workflow_version_id' => $run->workflow_version_id,
                'step_definition_id' => $definition->id, 'origin_instance_id' => $origin->id,
                'assigned_to' => $supervisor, 'followup_user_id' => $supervisor, 'waiting_party' => 'staff',
                'state' => 'ready', 'entered_at' => now(), 'creation_key' => 'withdrawal-step:'.$request->id,
                'result' => ['request_id' => $request->id]]);
            Operations::bump($case, $run);
            Operations::record($case, $run, $origin, $actorId, 'withdrawal.requested', $key, $fingerprint, ['request_id' => $request->id]);

            return $request;
        }, 3);
    }

    public function review(int $requestId, int $actorId, int $expectedRunVersion, string $key, bool $accept, string $reason, string $financialPlan = '', string $custodyPlan = ''): ActionRequest
    {
        Operations::key($key);
        $reason = $this->reason($reason);
        if ($accept) {
            $financialPlan = $this->reason($financialPlan);
            $custodyPlan = $this->reason($custodyPlan);
        }
        $fingerprint = Operations::fingerprint(['operation' => 'withdrawal.review', 'request_id' => $requestId, 'actor_id' => $actorId,
            'accept' => $accept, 'reason' => $reason, 'financial_plan' => $financialPlan, 'custody_plan' => $custodyPlan]);

        return DB::transaction(function () use ($requestId, $actorId, $expectedRunVersion, $key, $accept, $reason, $financialPlan, $custodyPlan, $fingerprint): ActionRequest {
            $reference = ActionRequest::findOrFail($requestId);
            [$case, $run] = Operations::lockRun((int) $reference->run_id);
            $request = ActionRequest::query()->where('case_id', $case->id)->lockForUpdate()->findOrFail($requestId);
            $step = StepInstance::where('run_id', $run->id)->where('creation_key', 'withdrawal-step:'.$request->id)->lockForUpdate()->firstOrFail();
            $this->access->authorizeStaff($actorId, 'appraisal.cases.withdrawal.review', $case, $step);
            if ((int) $step->assigned_to !== $actorId && ! $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step)) {
                throw new AuthorizationException;
            }
            if (Operations::replay($case, $key, $fingerprint)) {
                return $request;
            }
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            if ($request->type !== 'withdrawal' || $request->state !== 'open' || ! in_array($run->lifecycle, ['active', 'paused'], true)
                || (int) $run->primary_step_instance_id !== (int) $request->origin_instance_id) {
                throw new DomainException('The withdrawal source is no longer current.');
            }
            $hold = Hold::where('run_id', $run->id)->where('source_request_id', $request->id)->where('kind', 'withdrawal')->whereNull('released_at')->lockForUpdate()->firstOrFail();
            if ($accept) {
                foreach (CustodySession::where('origin_case_id', $case->id)->whereNull('closed_at')->get() as $session) {
                    if (! $this->access->isAllowed((int) $session->custodian_id, 'appraisal.custody.release', $case)) {
                        throw ValidationException::withMessages(['custody' => 'An active custodian must remain responsible for entrusted artwork.']);
                    }
                }
                $this->charges->cancelUnsettled($case);
            }
            $decision = Decision::create(['case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id,
                'actor_id' => $actorId, 'action_request_id' => $request->id, 'type' => $accept ? 'withdrawal_accepted' : 'withdrawal_declined',
                'reason' => $reason, 'context' => ['origin_instance_id' => $request->origin_instance_id, 'financial_plan' => $financialPlan, 'custody_plan' => $custodyPlan],
                'decided_at' => now(), 'operation_key' => 'withdrawal-decision:'.hash('sha256', $key)]);
            $request->forceFill(['state' => $accept ? 'accepted' : 'declined', 'resolved_decision_id' => $decision->id, 'resolved_at' => now()])->save();
            $step->forceFill(['state' => 'completed', 'ended_at' => now(), 'lock_version' => (int) $step->lock_version + 1])->save();
            $hold->forceFill(['released_at' => now(), 'released_by' => $actorId])->save();
            if ($accept) {
                $cancelledIds = [];
                foreach ($run->steps()->whereIn('state', ['ready', 'waiting', 'in_progress', 'suspended'])->lockForUpdate()->get() as $work) {
                    if (! in_array($work->definition->scope, ['custody_actual', 'financial_reconciliation', 'official_followup'], true)) {
                        $work->forceFill(['state' => 'cancelled', 'ended_at' => now(), 'lock_version' => (int) $work->lock_version + 1])->save();
                        $cancelledIds[] = (int) $work->id;
                    }
                }
                ReviewMission::where('run_id', $run->id)->whereNull('ended_at')->update(['state' => 'cancelled', 'ended_at' => now()]);
                Commission::where('run_id', $run->id)->whereIn('state', ['draft', 'active'])->update(['state' => 'cancelled']);
                $contractIds = ContractVersion::where('run_id', $run->id)->whereIn('state', ['draft', 'offered', 'signed'])->pluck('id');
                ContractVersion::whereIn('id', $contractIds)->update(['state' => 'cancelled']);
                SignatureChallenge::whereIn('contract_id', $contractIds)->whereNull('used_at')->whereNull('superseded_at')->update(['superseded_at' => now()]);
                ServiceRequest::where('origin_case_id', $case->id)->where('type', 'auction')->whereIn('state', ['requested', 'contracting'])->update(['state' => 'cancelled']);
                InformationRequest::where('run_id', $run->id)->whereNull('resolved_at')->update(['state' => 'cancelled', 'resolved_at' => now()]);
                Visit::where('run_id', $run->id)->whereNull('performed_at')->update(['state' => 'cancelled']);
                ActionRequest::where('run_id', $run->id)->where('state', 'open')->update(['state' => 'cancelled', 'resolved_at' => now()]);
                Hold::where('run_id', $run->id)->whereNull('released_at')->whereIn('scope', ['main_service', 'information', 'delivery_coordination'])->update(['released_at' => now(), 'released_by' => $actorId]);
                NotificationIntent::where('run_id', $run->id)->whereIn('step_instance_id', $cancelledIds)
                    ->where('state', 'pending')->whereNull('sms_log_id')->where('rule_key', 'like', 'reminder.%')->update(['state' => 'cancelled']);
                $run->forceFill(['primary_step_instance_id' => null, 'lifecycle' => 'closed', 'closure_reason' => 'withdrawn', 'closed_at' => now()])->save();
            }
            Operations::bump($case, $run);
            Operations::record($case, $run, $step, $actorId, $accept ? 'withdrawal.accepted' : 'withdrawal.declined', $key, $fingerprint, ['request_id' => $request->id, 'decision_id' => $decision->id]);

            return $request;
        }, 3);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 8000) {
            throw ValidationException::withMessages(['reason' => 'A specific reason or disposition within 8000 characters is required.']);
        }

        return $reason;
    }
}
