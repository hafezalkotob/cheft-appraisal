<?php

namespace Cheft\Appraisal\Operations;

use Cheft\Appraisal\Intake\IntakeRuntime;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use DomainException;

/** New definitions use this contract; existing intake versions keep their original behavior. */
final class OperationsRuntime implements StepHandler
{
    public const CONTRACT = 'ravi.operations.v1';

    public const SIDES = [
        'info.awaiting_customer' => ['information', 'ravi.information', null],
        'info.response_review' => ['information', 'ravi.information', 'appraisal.cases.information.review'],
        'withdrawal.review' => ['hold_resolution', 'ravi.withdrawal', 'appraisal.cases.withdrawal.review'],
        'custody.return_coordination' => ['custody_actual', 'ravi.custody', 'appraisal.custody.release'],
        'custody.discrepancy_review' => ['custody_actual', 'ravi.custody', 'appraisal.custody.discrepancy.manage'],
        'financial.reconciliation' => ['financial_reconciliation', 'ravi.financial', 'appraisal.financial.reconcile'],
    ];

    public const EDGES = [
        ['technical.documents_review', 'request_visit', 'visit.method_selection'],
        ['visit.method_selection', 'choose_ravi', 'custody.awaiting_receipt'],
        ['visit.method_selection', 'choose_ravi_held', 'visit.scheduling'],
        ['visit.method_selection', 'choose_onsite', 'visit.customer_quote'],
        ['visit.customer_quote', 'offer_quote', 'visit.customer_fee_due'],
        ['visit.customer_fee_due', 'accept_quote', 'visit.customer_fee_due'],
        ['visit.customer_fee_due', 'accept_included', 'visit.scheduling'],
        ['visit.customer_fee_due', 'revise_quote', 'visit.customer_quote'],
        ['visit.customer_fee_due', 'schedule_visit', 'visit.physical_review'],
        ['custody.awaiting_receipt', 'schedule_visit', 'visit.physical_review'],
        ['visit.scheduling', 'schedule_visit', 'visit.physical_review'],
        ['visit.physical_review', 'perform_visit', 'report.draft'],
    ];

    public function __construct(private readonly IntakeRuntime $intake) {}

    public function register(RuntimeRegistry $registry): void
    {
        $this->intake->register($registry, self::CONTRACT);
        foreach (['ravi.operations', 'ravi.withdrawal', 'ravi.custody', 'ravi.financial'] as $handler) {
            $registry->registerHandler(self::CONTRACT, $handler, 1, $this);
        }
    }

    public function enter(ExecutionContext $context): void
    {
        $this->intake->enter($context);
    }

    public function validate(ExecutionContext $context, string $action, array $input): void
    {
        if (($context->step->definition->policy['is_primary'] ?? true) === false || $action === 'withdraw') {
            throw new DomainException('Independent obligations and withdrawal decisions require their specific service.');
        }
        app(VisitService::class)->validateTransition($context, $action, $input);
    }
}
