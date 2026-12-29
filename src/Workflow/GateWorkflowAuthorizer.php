<?php

namespace Cheft\Appraisal\Workflow;

use App\Models\User;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

final class GateWorkflowAuthorizer implements WorkflowAuthorizer
{
    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if (! $this->knownAbility($ability)) {
            throw new AuthorizationException('Unknown appraisal workflow permission.');
        }

        $user = User::query()->findOrFail($actorId);
        if ($user->isRestricted()) {
            throw new AuthorizationException('A restricted account cannot execute appraisal work.');
        }
        Gate::forUser($user)->authorize($ability, [$case, $step]);
    }

    public function knownAbility(string $ability): bool
    {
        return in_array($ability, config('appraisal.permissions', []), true) && Gate::has($ability);
    }
}
