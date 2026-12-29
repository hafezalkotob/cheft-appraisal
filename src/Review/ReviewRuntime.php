<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Operations\OperationsRuntime;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use DomainException;

/** P-07 has a new contract: already published operations definitions remain unchanged. */
final class ReviewRuntime implements StepHandler
{
    public const CONTRACT = 'ravi.review.v1';

    public const SIDES = OperationsRuntime::SIDES;

    public const EDGES = [
        ['technical.documents_review', 'reuse_evidence', 'report.draft'],
        ['report.draft', 'sign_positive', 'result.choice'],
        ['report.draft', 'sign_negative', 'technical.negative_decision'],
        ['report.draft', 'sign_conflict', 'technical.result_review'],
        ['technical.negative_decision', 'technical_appeal', 'technical.appeal_review'],
        ['technical.negative_decision', 'reassign_technical', 'technical.documents_review'],
        ['technical.appeal_review', 'reassign_technical', 'technical.documents_review'],
        ['technical.result_review', 'reassign_technical', 'technical.documents_review'],
        ['technical.appeal_review', 'decline_appeal', 'technical.negative_decision'],
        ['technical.negative_decision', 'open_commission', 'commission.minutes'],
        ['technical.appeal_review', 'open_commission', 'commission.minutes'],
        ['technical.result_review', 'open_commission', 'commission.minutes'],
        ['technical.result_review', 'issue_certificate', 'result.choice'],
        ['commission.minutes', 'minutes_positive', 'result.choice'],
        ['commission.minutes', 'minutes_negative', 'technical.negative_decision'],
        ['commission.minutes', 'minutes_conflict', 'technical.result_review'],
    ];

    public function __construct(private readonly IntakeRuntime $intake, private readonly OperationsRuntime $operations) {}

    public function register(RuntimeRegistry $registry, string $contract = self::CONTRACT): void
    {
        $this->intake->register($registry, $contract);
        foreach (['ravi.operations', 'ravi.withdrawal', 'ravi.custody', 'ravi.financial'] as $handler) {
            $registry->registerHandler($contract, $handler, 1, $this->operations);
        }
        $registry->registerHandler($contract, 'ravi.review', 1, $this)
            ->registerGuard($contract, 'ravi.review.close', function (ExecutionContext $context, string $action, array $input): bool {
                $this->validate($context, $action, $input);

                return ($action === 'final_reject' && ($input['closure_reason'] ?? null) === 'rejected')
                    || ($action === 'finish_appraisal' && ($input['closure_reason'] ?? null) === 'appraised_only');
            })
            ->registerEffect($contract, 'ravi.review.close', static function (): void {});
    }

    public function enter(ExecutionContext $context): void
    {
        $this->intake->enter($context);
    }

    public function validate(ExecutionContext $context, string $action, array $input): void
    {
        if ($action === 'request_visit' && $context->step->definition->code === 'technical.documents_review') {
            $this->operations->validate($context, $action, $input);

            return;
        }
        if ($action === 'withdraw' || ($context->step->definition->policy['is_primary'] ?? true) === false) {
            throw new DomainException('Use the dedicated obligation service.');
        }
        $decision = Decision::find($input['decision_id'] ?? null);
        if (! $decision || (int) $decision->case_id !== (int) $context->case->id || (int) $decision->run_id !== (int) $context->run->id
            || (int) $decision->step_instance_id !== (int) $context->step->id || (int) $decision->actor_id !== $context->actorId || $decision->type !== 'review.'.$action) {
            throw new DomainException('A matching recorded review decision is required.');
        }
        app(ResultService::class)->validateTransition($context, $action, $input, $decision);
    }
}
