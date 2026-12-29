<?php

namespace Cheft\Appraisal\Operations;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Models\Next\WorkflowStep;
use Cheft\Appraisal\Models\Next\WorkflowTransition;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class OperationsDefinitionFactory
{
    public function __construct(private readonly DefinitionFactory $intake, private readonly CaseAccess $access) {}

    public function draft(int $actorId, int $supervisorId, int $appealHours, int $coordinatorId, int $financialId, array $appraisalFee, array $visitFee): WorkflowVersion
    {
        foreach (['appraisal.cases.withdrawal.review', 'appraisal.workflow.advance'] as $permission) {
            if (! $this->access->isAllowed($supervisorId, $permission)) {
                throw ValidationException::withMessages(['settings' => 'The supervisor must be authorized for workflow actions and withdrawal review.']);
            }
        }
        foreach ([[$coordinatorId, 'appraisal.visits.coordinate'], [$financialId, 'appraisal.financial.reconcile']] as [$id, $permission]) {
            if (! $this->access->isAllowed($id, $permission) || ! $this->access->isAllowed($id, 'appraisal.cases.view')) {
                throw ValidationException::withMessages(['settings' => 'An active authorized coordinator and financial reviewer are required.']);
            }
        }
        if (! $this->access->isAllowed($coordinatorId, 'appraisal.workflow.advance')) {
            throw ValidationException::withMessages(['settings' => 'The visit coordinator must be authorized for workflow actions.']);
        }
        $appraisalFee = $this->tariff($appraisalFee, 'amount_rial');
        $visitFee = $this->tariff($visitFee, 'base_rial');

        return DB::transaction(function () use ($actorId, $supervisorId, $appealHours, $coordinatorId, $financialId, $appraisalFee, $visitFee): WorkflowVersion {
            $version = $this->intake->draft($actorId, $supervisorId, $appealHours);
            $version->forceFill(['runtime_contract' => OperationsRuntime::CONTRACT, 'policy_snapshot' => $version->policy_snapshot + [
                'coordinator_id' => $coordinatorId, 'financial_reviewer_id' => $financialId,
                'appraisal_fee' => $appraisalFee, 'visit_fee' => $visitFee,
            ]])->save();
            $steps = $version->steps()->get()->keyBy('code');
            $technical = $steps['technical.documents_review'];
            $technical->forceFill(['handler_key' => 'ravi.operations'])->save();
            $newCodes = array_unique(array_column(OperationsRuntime::EDGES, 2));
            foreach ($newCodes as $code) {
                $applicant = match ($code) {
                    'visit.method_selection' => ['choose_ravi', 'choose_ravi_held', 'choose_onsite'],
                    'visit.customer_fee_due' => ['accept_quote', 'accept_included'], default => [],
                };
                $steps[$code] = WorkflowStep::create([
                    'workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => explode('.', $code)[0],
                    'kind' => 'wait', 'scope' => 'main_service', 'permission_key' => null,
                    'handler_key' => 'ravi.operations', 'handler_version' => 1, 'policy' => ['applicant_actions' => $applicant],
                ]);
                // End edges reserve a structural path, but direct withdrawal transitions are rejected.
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$code]->id,
                    'action_key' => 'withdraw', 'target_kind' => 'end', 'guard_key' => 'ravi.close', 'effect_key' => 'ravi.close', 'priority' => 0]);
            }
            foreach (OperationsRuntime::EDGES as [$from, $action, $to]) {
                WorkflowTransition::create(['workflow_version_id' => $version->id, 'from_step_id' => $steps[$from]->id,
                    'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $steps[$to]->id, 'priority' => 0]);
            }
            foreach (OperationsRuntime::SIDES as $code => [$scope, $handler, $permission]) {
                if ($steps->has($code)) {
                    continue;
                }
                WorkflowStep::create(['workflow_version_id' => $version->id, 'code' => $code, 'phase_code' => explode('.', $code)[0],
                    'kind' => 'human', 'scope' => $scope, 'permission_key' => $permission,
                    'handler_key' => $handler, 'handler_version' => 1, 'policy' => ['is_primary' => false]]);
            }

            return $version;
        }, 3);
    }

    private function tariff(array $tariff, string $amount): array
    {
        if (array_diff(array_keys($tariff), [$amount, 'currency', 'label', 'version'])) {
            throw ValidationException::withMessages(['tariff' => 'Unknown tariff fields.']);
        }

        $validated = Validator::make($tariff, [$amount => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'currency' => ['required', 'in:IRR'], 'label' => ['required', 'string', 'max:200'], 'version' => ['required', 'string', 'max:80']])->validate();
        $validated[$amount] = (int) $validated[$amount];

        return $validated;
    }
}
