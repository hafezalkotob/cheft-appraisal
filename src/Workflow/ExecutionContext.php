<?php

namespace Cheft\Appraisal\Workflow;

use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;

final readonly class ExecutionContext
{
    public function __construct(
        public CaseFile $case,
        public WorkflowRun $run,
        public StepInstance $step,
        public int $actorId,
    ) {}
}
