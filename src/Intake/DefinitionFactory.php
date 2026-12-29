<?php

namespace Cheft\Appraisal\Intake;

use Cheft\Appraisal\Models\Next\WorkflowDefinition;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Explicit preparation only. Neither provider boot nor installation activates this definition. */
final class DefinitionFactory
{
    public function __construct(private readonly CaseAccess $access) {}

    public function draft(int $actorId, int $supervisorId, int $appealHours): WorkflowVersion
    {
        if (! $this->access->isAllowed($actorId, 'appraisal.definitions.edit')) {
            throw new AuthorizationException;
        }
        if ($appealHours < 1 || $appealHours > 8760 || ! $this->access->isAllowed($supervisorId, 'appraisal.cases.supervise') || ! $this->access->isAllowed($supervisorId, 'appraisal.cases.view')) {
            throw ValidationException::withMessages(['settings' => 'An authorized supervisor and explicit appeal period (1–8760 hours) are required.']);
        }

        return DB::transaction(function () use ($supervisorId, $appealHours): WorkflowVersion {
            $workflow = WorkflowDefinition::firstOrCreate(['code' => IntakeRuntime::WORKFLOW], ['name' => 'Ravi appraisal intake']);
            $workflow = WorkflowDefinition::query()->lockForUpdate()->findOrFail($workflow->id);
            $version = WorkflowVersion::create([
                'workflow_id' => $workflow->id, 'version_no' => (int) $workflow->versions()->max('version_no') + 1,
                'runtime_contract' => IntakeRuntime::CONTRACT, 'policy_snapshot' => [
                    'entry_step_code' => 'supervision.review', 'supervisor_id' => $supervisorId,
                    'appeal_hours' => $appealHours, 'applicant_commands' => true,
                ],
            ]);
            $steps = [];
            foreach (IntakeRuntime::ACTIONS as $code => $actions) {
                $permission = match ($code) {
                    'supervision.review' => 'appraisal.cases.supervise',
                    'intake.assignment', 'technical.assignment' => 'appraisal.cases.assign',
                    'intake.review', 'intake.appeal_review' => 'appraisal.intake.review',
                    'technical.documents_review' => 'appraisal.technical.review', default => null,
                };
                $steps[$code] = WorkflowStep::create([
                    'workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => explode('.', $code)[0],
                    'kind' => $permission ? 'human' : 'wait', 'scope' => 'main_service', 'permission_key' => $permission,
                    'handler_key' => 'ravi.intake', 'handler_version' => 1,
                    'policy' => ['applicant_actions' => array_values(array_intersect($actions, ['appeal', 'withdraw']))],
                ]);
            }
            foreach (['info.awaiting_customer' => 'wait', 'info.response_review' => 'human'] as $code => $kind) {
                WorkflowStep::create([
                    'workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => 'information',
                    'kind' => $kind, 'scope' => 'information', 'handler_key' => 'ravi.information', 'handler_version' => 1,
                    'permission_key' => $kind === 'human' ? 'appraisal.cases.information.review' : null, 'policy' => ['is_primary' => false],
                ]);
            }
            $edges = [
                ['supervision.review', 'ready_intake', 'intake.assignment'],
                ['intake.assignment', 'assign_intake', 'intake.appeal_review', 'ravi.appeal_pending', 0],
                ['intake.assignment', 'assign_intake', 'intake.review', null, 1],
                ['intake.review', 'approve', 'technical.assignment'], ['intake.review', 'negative', 'intake.negative_decision'],
                ['intake.appeal_review', 'approve', 'technical.assignment'], ['intake.appeal_review', 'negative', 'intake.negative_decision'],
                ['technical.assignment', 'assign_technical', 'technical.documents_review'],
            ];
            foreach (['appeal', 'reconsider'] as $action) {
                $edges[] = ['intake.negative_decision', $action, 'intake.assignment', 'ravi.reassign', 0];
                $edges[] = ['intake.negative_decision', $action, 'intake.appeal_review', null, 1];
            }
            foreach ($edges as $edge) {
                [$from, $action, $to, $guard, $priority] = $edge + [3 => null, 4 => 0];
                WorkflowTransition::create([
                    'workflow_version_id' => $version->id, 'from_step_id' => $steps[$from]->id, 'action_key' => $action,
                    'to_step_id' => $steps[$to]->id, 'target_kind' => 'step', 'guard_key' => $guard ?? null, 'priority' => $priority ?? 0,
                ]);
            }
            foreach ($steps as $code => $step) {
                foreach (array_intersect(IntakeRuntime::ACTIONS[$code], ['withdraw', 'final_reject']) as $action) {
                    WorkflowTransition::create([
                        'workflow_version_id' => $version->id, 'from_step_id' => $step->id, 'action_key' => $action,
                        'target_kind' => 'end', 'guard_key' => 'ravi.close', 'effect_key' => 'ravi.close', 'priority' => 0,
                    ]);
                }
            }

            return $version;
        }, 3);
    }
}
