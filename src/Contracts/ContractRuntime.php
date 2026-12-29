<?php

namespace Cheft\Appraisal\Contracts;

use Cheft\Appraisal\Review\ReviewRuntime;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use DomainException;

final class ContractRuntime implements StepHandler
{
    public const CONTRACT = 'ravi.contract.v1';

    public const SIDES = [...ReviewRuntime::SIDES, 'official.requested' => ['official_followup', 'ravi.official', 'appraisal.services.official.followup']];

    public const EDGES = [
        ['result.choice', 'request_auction', 'contract.draft'],
        ['contract.draft', 'offer_contract', 'contract.customer_review'],
        ['contract.customer_review', 'revise_contract', 'contract.draft'],
        ['contract.ravi_signature', 'revise_contract', 'contract.draft'],
        ['contract.customer_review', 'applicant_signed', 'contract.ravi_signature'],
    ];

    public function __construct(private readonly ReviewRuntime $review) {}

    public function register(RuntimeRegistry $registry): void
    {
        $this->review->register($registry, self::CONTRACT);
        $registry->registerHandler(self::CONTRACT, 'ravi.contract', 1, $this)->registerHandler(self::CONTRACT, 'ravi.official', 1, $this)
            ->registerGuard(self::CONTRACT, 'ravi.contract.close', function (ExecutionContext $context, string $action, array $input): bool {
                $this->validate($context, $action, $input);

                return $action === 'ravi_signed' && ($input['closure_reason'] ?? null) === 'contract_completed';
            })->registerEffect(self::CONTRACT, 'ravi.contract.close', static function (): void {});
    }

    public function enter(ExecutionContext $context): void
    {
        $this->review->enter($context);
    }

    public function validate(ExecutionContext $context, string $action, array $input): void
    {
        if ($action === 'finish_appraisal') {
            $this->review->validate($context, $action, $input);

            return;
        }
        if (($context->step->definition->policy['is_primary'] ?? true) === false) {
            throw new DomainException('Use the dedicated follow-up service.');
        }
        ContractWork::validate($context, $action, $input);
    }
}
