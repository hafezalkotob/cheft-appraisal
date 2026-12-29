<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Illuminate\Support\Facades\DB;

final class ReviewDefinitionFactory
{
    public function __construct(private readonly OperationsDefinitionFactory $operations) {}

    public function draft(int $actorId, int $supervisorId, int $appealHours, int $coordinatorId, int $financialId, array $appraisalFee, array $visitFee): WorkflowVersion
    {
        return DB::transaction(function () use ($actorId, $supervisorId, $appealHours, $coordinatorId, $financialId, $appraisalFee, $visitFee): WorkflowVersion {
            $version = $this->operations->draft($actorId, $supervisorId, $appealHours, $coordinatorId, $financialId, $appraisalFee, $visitFee);
            $version->forceFill(['runtime_contract' => ReviewRuntime::CONTRACT])->save();
            $steps = $version->steps()->get()->keyBy('code');
            foreach (array_unique(array_merge(array_column(ReviewRuntime::EDGES, 0), array_column(ReviewRuntime::EDGES, 2))) as $code) {
                $attributes = ['workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => explode('.', $code)[0],
                    'kind' => 'wait', 'scope' => 'main_service', 'permission_key' => null, 'handler_key' => 'ravi.review', 'handler_version' => 1,
                    'policy' => ['applicant_actions' => match ($code) {
                        'technical.negative_decision' => ['technical_appeal'], 'result.choice' => ['finish_appraisal'], default => []
                    }]];
                if ($steps->has($code)) {
                    $steps[$code]->forceFill($attributes)->save();
                } else {
                    $steps[$code] = WorkflowStep::create($attributes);
                    WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$code]->id,
                        'action_key' => 'withdraw', 'target_kind' => 'end', 'guard_key' => 'ravi.close', 'effect_key' => 'ravi.close', 'priority' => 0]);
                }
            }
            foreach (ReviewRuntime::EDGES as [$from, $action, $to]) {
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$from]->id,
                    'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $steps[$to]->id, 'priority' => 0]);
            }
            foreach (['technical.negative_decision' => 'final_reject', 'result.choice' => 'finish_appraisal'] as $code => $action) {
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$code]->id,
                    'action_key' => $action, 'target_kind' => 'end', 'guard_key' => 'ravi.review.close', 'effect_key' => 'ravi.review.close', 'priority' => 0]);
            }

            return $version;
        }, 3);
    }
}
