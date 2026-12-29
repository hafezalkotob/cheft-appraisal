<?php

namespace Cheft\Appraisal\Intake;

use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;

/** v1 stops at technical document review. Later services need a new supported contract. */
final class IntakeRuntime implements StepHandler
{
    public const CONTRACT = 'ravi.intake.v1';

    public const WORKFLOW = 'ravi-appraisal';

    public const ACTIONS = [
        'supervision.review' => ['ready_intake', 'withdraw'],
        'intake.assignment' => ['assign_intake', 'withdraw'],
        'intake.review' => ['approve', 'negative', 'withdraw'],
        'intake.appeal_review' => ['approve', 'negative', 'withdraw'],
        'intake.negative_decision' => ['appeal', 'reconsider', 'final_reject', 'withdraw'],
        'technical.assignment' => ['assign_technical', 'withdraw'],
        'technical.documents_review' => ['withdraw'],
    ];

    public const ABILITY = [
        'ready_intake' => 'appraisal.cases.supervise', 'assign_intake' => 'appraisal.cases.assign',
        'approve' => 'appraisal.intake.review', 'negative' => 'appraisal.intake.review',
        'appeal' => 'appraisal.cases.reconsider', 'reconsider' => 'appraisal.cases.reconsider',
        'assign_technical' => 'appraisal.cases.assign', 'final_reject' => 'appraisal.cases.final_reject',
    ];

    public function __construct(private readonly CaseAccess $access) {}

    public function register(RuntimeRegistry $registry, string $contract = self::CONTRACT): void
    {
        $registry->registerRuntime($contract)
            ->registerHandler($contract, 'ravi.intake', 1, $this)
            ->registerHandler($contract, 'ravi.information', 1, $this)
            ->registerGuard($contract, 'ravi.reassign', fn (ExecutionContext $context, string $action, array $input): bool => ($input['reassign_required'] ?? false) === true)
            ->registerGuard($contract, 'ravi.appeal_pending', fn (ExecutionContext $context): bool => ActionRequest::where('run_id', $context->run->id)->where('state', 'open')->where('type', 'intake_appeal')->exists())
            ->registerGuard($contract, 'ravi.close', function (ExecutionContext $context, string $action, array $input): bool {
                $this->validate($context, $action, $input);

                return in_array($action, ['withdraw', 'final_reject'], true)
                    && ($input['closure_reason'] ?? null) === ($action === 'withdraw' ? 'withdrawn' : 'rejected');
            })
            ->registerEffect($contract, 'ravi.close', function (ExecutionContext $context, string $action): void {
                // Custody and finances are separate. Only unfinished appraisal work is cancelled.
                ReviewMission::where('run_id', $context->run->id)->whereNull('ended_at')->update(['state' => 'cancelled', 'ended_at' => now()]);
                InformationRequest::where('run_id', $context->run->id)->whereNull('resolved_at')->update(['state' => 'cancelled', 'resolved_at' => now()]);
            });
    }

    public static function assertVersion(WorkflowVersion $version): void
    {
        if (! in_array($version->runtime_contract, [self::CONTRACT, 'ravi.operations.v1', 'ravi.review.v1', 'ravi.contract.v1'], true) || $version->state !== 'published' || $version->published_at === null
            || (int) ($version->policy_snapshot['appeal_hours'] ?? 0) < 1
            || (int) ($version->policy_snapshot['supervisor_id'] ?? 0) < 1) {
            throw new DomainException('A published, configured intake workflow is required.');
        }
    }

    public function enter(ExecutionContext $context): void
    {
        $submission = $context->case->currentSubmission;
        if ($submission === null || $submission->state !== 'submitted' || $submission->submitted_at === null
            || (int) $submission->case_id !== (int) $context->case->id
            || (int) $submission->form_id !== (int) $context->case->applicant_form_id) {
            throw new DomainException('Submitted evidence is required before entering appraisal work.');
        }
    }

    public function validate(ExecutionContext $context, string $action, array $input): void
    {
        if ($action === 'withdraw') {
            throw new DomainException('The withdrawal review service is not activated in this runtime.');
        }
        $code = $context->step->definition->code;
        if (! in_array($action, self::ACTIONS[$code] ?? [], true)) {
            throw new DomainException('This intake handler does not support that action.');
        }
        $owner = $this->access->owns($context->actorId, $context->case);
        if ($owner && ! in_array($action, ['appeal', 'withdraw'], true)) {
            throw new AuthorizationException;
        }
        if (! $owner) {
            $this->access->authorizeStaff($context->actorId, self::ABILITY[$action], $context->case, $context->step);
        }
        $decision = Decision::find($input['decision_id'] ?? null);
        $expectedType = match ($action) {
            'negative' => 'intake_negative', 'approve' => 'intake_approved', 'final_reject' => 'final_rejection', default => $action
        };
        if (! $decision || (int) $decision->case_id !== (int) $context->case->id || (int) $decision->run_id !== (int) $context->run->id
            || (int) $decision->step_instance_id !== (int) $context->step->id || (int) $decision->actor_id !== $context->actorId || $decision->type !== $expectedType) {
            throw new DomainException('A matching recorded domain decision is required.');
        }
        if ($action === 'assign_technical') {
            $mission = ReviewMission::findOrFail($input['mission_id'] ?? null);
            if ((int) $mission->case_id !== (int) $context->case->id || (int) $mission->run_id !== (int) $context->run->id
                || (int) $mission->submission_id !== (int) $context->case->current_submission_id || $mission->ended_at !== null) {
                throw new DomainException('A valid technical mission pinned to this submission is required.');
            }
        }
    }
}
