<?php

namespace Cheft\Appraisal\Contracts;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Review\ReviewDefinitionFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ContractDefinitionFactory
{
    public function __construct(private readonly ReviewDefinitionFactory $review, private readonly CaseAccess $access) {}

    public function draft(int $actorId, int $supervisorId, int $appealHours, int $coordinatorId, int $financialId, array $appraisalFee, array $visitFee, int $contractManagerId, int $officialFollowupId): WorkflowVersion
    {
        foreach ([[$contractManagerId, 'appraisal.contracts.prepare'], [$contractManagerId, 'appraisal.workflow.advance'], [$officialFollowupId, 'appraisal.services.official.followup']] as [$id, $ability]) {
            if (! $this->access->isAllowed($id, $ability) || ! $this->access->isAllowed($id, 'appraisal.cases.view')) {
                throw ValidationException::withMessages(['settings' => 'Configure active authorized contract and official-request follow-up staff.']);
            }
        }

        return DB::transaction(function () use ($actorId, $supervisorId, $appealHours, $coordinatorId, $financialId, $appraisalFee, $visitFee, $contractManagerId, $officialFollowupId): WorkflowVersion {
            $version = $this->review->draft($actorId, $supervisorId, $appealHours, $coordinatorId, $financialId, $appraisalFee, $visitFee);
            $version->forceFill(['runtime_contract' => ContractRuntime::CONTRACT, 'policy_snapshot' => $version->policy_snapshot + ['contract_manager_id' => $contractManagerId, 'official_followup_id' => $officialFollowupId]])->save();
            $steps = $version->steps()->get()->keyBy('code');
            $choice = $steps['result.choice'];
            $choice->forceFill(['handler_key' => 'ravi.contract', 'policy' => ['applicant_actions' => ['request_auction', 'finish_appraisal']]])->save();
            foreach (['contract.draft', 'contract.customer_review', 'contract.ravi_signature'] as $code) {
                $steps[$code] = WorkflowStep::create(['workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => 'contract',
                    'kind' => 'wait', 'scope' => 'main_service', 'permission_key' => null, 'handler_key' => 'ravi.contract', 'handler_version' => 1,
                    'policy' => ['applicant_actions' => $code === 'contract.customer_review' ? ['applicant_signed'] : []]]);
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$code]->id, 'action_key' => 'withdraw', 'target_kind' => 'end', 'guard_key' => 'ravi.close', 'effect_key' => 'ravi.close', 'priority' => 0]);
            }
            foreach (ContractRuntime::EDGES as [$from, $action, $to]) {
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$from]->id, 'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $steps[$to]->id, 'priority' => 0]);
            }
            WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps['contract.ravi_signature']->id, 'action_key' => 'ravi_signed', 'target_kind' => 'end', 'guard_key' => 'ravi.contract.close', 'effect_key' => 'ravi.contract.close', 'priority' => 0]);
            WorkflowStep::create(['workflow_version_id' => $version->id, 'code' => 'official.requested', 'phase_code' => 'official', 'kind' => 'human', 'scope' => 'official_followup', 'permission_key' => 'appraisal.services.official.followup',
                'handler_key' => 'ravi.official', 'handler_version' => 1, 'policy' => ['is_primary' => false]]);

            return $version;
        }, 3);
    }
}
