<?php

namespace Cheft\Appraisal\Workflow;

use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;

interface WorkflowAuthorizer
{
    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void;

    public function knownAbility(string $ability): bool;
}
