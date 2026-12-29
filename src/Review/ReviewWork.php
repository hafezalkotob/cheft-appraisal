<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

/** Database-only helpers. Callers hold a transaction before locking. */
final class ReviewWork
{
    public static function lock(int $caseId): array
    {
        $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
        $run = WorkflowRun::where('case_id', $case->id)->lockForUpdate()->findOrFail($case->main_run_id);
        $step = StepInstance::where('run_id', $run->id)->lockForUpdate()->findOrFail($run->primary_step_instance_id);

        return [$case, $run, $step];
    }

    public static function active(CaseFile $case, WorkflowRun $run, StepInstance $step, array $codes): void
    {
        if ((int) $case->main_run_id !== (int) $run->id || (int) $run->primary_step_instance_id !== (int) $step->id
            || ! in_array($run->definition->runtime_contract, [ReviewRuntime::CONTRACT, ContractRuntime::CONTRACT], true) || $run->lifecycle !== 'active'
            || ! in_array($step->state, ['ready', 'waiting', 'in_progress'], true) || ! in_array($step->definition->code, $codes, true)
            || Hold::where('run_id', $run->id)->whereNull('released_at')->where(fn ($q) => $q->where('scope', 'main_service')->orWhere('target_instance_id', $step->id))->exists()) {
            throw new DomainException('The current appraisal work does not permit this operation.');
        }
    }

    public static function staff(CaseFile $case, StepInstance $step, int $actorId, string $ability, bool $assigned = true): void
    {
        $access = app(CaseAccess::class);
        $access->authorizeStaff($actorId, $ability, $case, $step);
        if (! $access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step)
            || ($assigned && (int) $step->assigned_to !== $actorId && ! $access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step))) {
            throw new AuthorizationException;
        }
    }

    public static function advance(CaseFile $case, WorkflowRun $run, StepInstance $step, int $actorId, string $action, string $key, array $input = [], ?int $nextAssignee = null, ?int $missionId = null): Decision
    {
        $decision = isset($input['decision_id']) ? Decision::findOrFail($input['decision_id']) : Decision::create([
            'case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id, 'actor_id' => $actorId,
            'type' => 'review.'.$action, 'reason' => $input['reason'] ?? $action, 'context' => $input,
            'source_report_id' => $input['report_id'] ?? null, 'source_minutes_id' => $input['minutes_id'] ?? null,
            'action_request_id' => $input['action_request_id'] ?? null, 'decided_at' => now(),
            'operation_key' => 'review-decision:'.hash('sha256', $key),
        ]);
        $supervisor = (int) $run->definition->policy_snapshot['supervisor_id'];
        $assignment = ['assigned_to' => $nextAssignee ?? $supervisor, 'followup_user_id' => $supervisor,
            'waiting_party' => $nextAssignee !== null && $nextAssignee !== $supervisor ? 'expert' : 'staff', 'mission_id' => $missionId];
        if (in_array($action, ['sign_positive', 'minutes_positive', 'issue_certificate'], true)) {
            $assignment['assigned_to'] = (int) $case->user_id;
            $assignment['waiting_party'] = 'applicant';
        }
        $owner = app(CaseAccess::class)->owns($actorId, $case);
        app(WorkflowEngine::class)->transition($step->id, $action, $input + ['decision_id' => (int) $decision->id], $actorId,
            (int) $run->lock_version, (int) $step->lock_version, 'review-transition:'.hash('sha256', $key), $assignment, $owner);
        if (in_array($action, ['reassign_technical', 'open_commission', 'decline_appeal'], true)) {
            ActionRequest::where('run_id', $run->id)->where('type', 'technical_appeal')->where('state', 'open')
                ->update(['state' => 'resolved', 'resolved_decision_id' => $decision->id, 'resolved_at' => now()]);
        }
        $case->refresh();
        $run->refresh();

        return $decision;
    }
}
