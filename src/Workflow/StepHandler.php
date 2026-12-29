<?php

namespace Cheft\Appraisal\Workflow;

/** Trusted application code. Hooks may write within the current transaction, never call a network service. */
interface StepHandler
{
    public function enter(ExecutionContext $context): void;

    public function validate(ExecutionContext $context, string $action, array $input): void;
}
