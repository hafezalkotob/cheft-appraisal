<?php

namespace Cheft\Appraisal\Operations;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;

final class WithdrawalPresenter
{
    public function __construct(private readonly CaseAccess $access) {}

    public function view(CaseFile $case, int $actorId): array
    {
        $run = $case->mainRun;
        if (! $run || ! in_array($run->definition->runtime_contract, [OperationsRuntime::CONTRACT, 'ravi.review.v1', 'ravi.contract.v1'], true)) {
            return ['available' => false];
        }
        $open = ActionRequest::where('run_id', $run->id)->where('type', 'withdrawal')->where('state', 'open')->first();
        $step = $open ? StepInstance::where('run_id', $run->id)->where('creation_key', 'withdrawal-step:'.$open->id)->first() : null;

        return ['available' => true, 'run_version' => (int) $run->lock_version,
            'can_request' => ! $open && $this->access->owns($actorId, $case) && in_array($run->lifecycle, ['active', 'paused'], true),
            'open' => $open ? ['id' => (int) $open->id, 'reason' => $open->reason,
                'can_review' => ! $this->access->owns($actorId, $case) && $this->access->isAllowed($actorId, 'appraisal.cases.withdrawal.review', $case, $step)
                    && ($step && ((int) $step->assigned_to === $actorId || $this->access->isAllowed($actorId, 'appraisal.workflow.override_assignment', $case, $step)))] : null];
    }
}
