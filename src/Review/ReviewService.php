<?php

namespace Cheft\Appraisal\Review;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\Visit;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReviewService
{
    public const ACTIONS = ['technical_appeal', 'reassign_technical', 'decline_appeal', 'final_reject', 'issue_certificate', 'finish_appraisal', 'reuse_evidence'];

    public function __construct(private readonly CaseAccess $access) {}

    public function act(int $caseId, int $actorId, string $action, array $input, int $expectedRunVersion, int $expectedStepVersion, string $key): CaseFile
    {
        Operations::key($key);
        if (! in_array($action, self::ACTIONS, true) || array_diff(array_keys($input), ['reason', 'assignee_id', 'evidence_basis'])) {
            throw ValidationException::withMessages(['action' => 'Unsupported review input.']);
        }
        $fingerprint = Operations::fingerprint(['case_id' => $caseId, 'actor_id' => $actorId, 'action' => $action, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $actorId, $action, $input, $expectedRunVersion, $expectedStepVersion, $key, $fingerprint): CaseFile {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            $owner = $this->access->owns($actorId, $case);
            if ($owner) {
                $user = User::find($actorId);
                if (! in_array($action, ['technical_appeal', 'finish_appraisal'], true) || ! $user || $user->isRestricted() || ! $user->mobile_verified_at) {
                    throw new AuthorizationException;
                }
            } else {
                $ability = match ($action) {
                    'reassign_technical' => 'appraisal.cases.assign', 'final_reject' => 'appraisal.cases.final_reject', 'issue_certificate' => 'appraisal.certificates.issue', 'reuse_evidence' => 'appraisal.technical.review', default => 'appraisal.cases.reconsider'
                };
                $this->access->authorizeStaff($actorId, $ability, $case);
                if ($action === 'technical_appeal' || $action === 'finish_appraisal') {
                    throw new AuthorizationException;
                }
            }
            if (Operations::replay($case, $key, $fingerprint)) {
                return $case;
            }
            [$case, $run, $step] = ReviewWork::lock($caseId);
            $codes = match ($action) {
                'technical_appeal', 'final_reject' => ['technical.negative_decision'], 'finish_appraisal' => ['result.choice'],
                'decline_appeal' => ['technical.appeal_review'], 'issue_certificate' => ['technical.result_review'],
                'reuse_evidence' => ['technical.documents_review'], default => ['technical.negative_decision', 'technical.appeal_review', 'technical.result_review'],
            };
            ReviewWork::active($case, $run, $step, $codes);
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            if (! $owner) {
                ReviewWork::staff($case, $step, $actorId, $ability, $action === 'reuse_evidence');
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($action !== 'finish_appraisal' && ($reason === '' || mb_strlen($reason) > 8000)) {
                throw ValidationException::withMessages(['reason' => 'A specific reason within 8000 characters is required.']);
            }
            $engineInput = ['reason' => $reason ?: 'Appraisal completed without further service'];
            $missionId = null;
            $assignee = null;
            if ($action === 'technical_appeal') {
                $negative = ResultService::negative($run);
                if (now()->gt($negative->context['appeal_until'])) {
                    throw ValidationException::withMessages(['reason' => 'The announced appeal period has ended; contact the supervisor with new evidence.']);
                }
                $requestKey = 'technical-appeal:'.hash('sha256', $negative->id.':'.$actorId.':'.preg_replace('/\s+/u', ' ', $reason));
                if (ActionRequest::where('request_key', $requestKey)->exists()) {
                    throw ValidationException::withMessages(['reason' => 'This reason was already considered for this result.']);
                }
                $request = ActionRequest::create(['case_id' => $case->id, 'run_id' => $run->id, 'origin_instance_id' => $step->id,
                    'requested_by' => $actorId, 'source_decision_id' => $negative->id, 'source_report_id' => $negative->source_report_id,
                    'type' => 'technical_appeal', 'reason' => $reason, 'request_key' => $requestKey]);
                $engineInput['action_request_id'] = (int) $request->id;
            } elseif ($action === 'reassign_technical') {
                $assignee = filter_var($input['assignee_id'] ?? null, FILTER_VALIDATE_INT);
                if (! in_array($assignee, array_column($this->access->candidates($case, 'technical'), 'id'), true)
                    || ! $this->access->isAllowed($assignee, 'appraisal.workflow.advance', $case)) {
                    throw ValidationException::withMessages(['assignee_id' => 'Choose an active qualified technical expert.']);
                }
                $prior = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->whereNotNull('ended_at')->orderByDesc('sequence_no')->firstOrFail();
                $basis = $input['evidence_basis'] ?? 'new_visit';
                if (! in_array($basis, ['existing', 'new_visit'], true)) {
                    throw ValidationException::withMessages(['evidence_basis' => 'Specify whether a new visit is required.']);
                }
                $evidence = $basis === 'existing' ? ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)
                    ->whereHas('visits', fn ($q) => $q->where('state', 'performed')->whereNotNull('performed_at'))->orderByDesc('sequence_no')->first() : null;
                if ($basis === 'existing' && ! $evidence) {
                    throw ValidationException::withMessages(['evidence_basis' => 'There is no performed physical review to reuse.']);
                }
                $decision = Decision::create(['case_id' => $case->id, 'run_id' => $run->id, 'step_instance_id' => $step->id, 'actor_id' => $actorId,
                    'type' => 'review.reassign_technical', 'reason' => $reason, 'context' => ['evidence_basis' => ['kind' => $basis, 'reason' => $reason, 'mission_id' => $evidence?->id]],
                    'decided_at' => now(), 'operation_key' => 'review-decision:'.hash('sha256', $key)]);
                $mission = ReviewMission::create(['case_id' => $case->id, 'run_id' => $run->id, 'category_id' => $case->category_id,
                    'form_id' => $case->expert_form_id, 'submission_id' => $case->current_submission_id, 'expert_id' => $assignee,
                    'assigned_by' => $actorId, 'source_mission_id' => $prior->id, 'source_decision_id' => $decision->id,
                    'type' => 'technical', 'sequence_no' => (int) ReviewMission::where('case_id', $case->id)->max('sequence_no') + 1,
                    'reason' => $reason, 'assigned_at' => now()]);
                $missionId = (int) $mission->id;
                $engineInput += ['decision_id' => (int) $decision->id, 'mission_id' => $missionId];
            } elseif ($action === 'reuse_evidence') {
                $mission = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->lockForUpdate()->findOrFail($step->mission_id);
                $prior = self::evidenceMission($mission);
                if ((int) $mission->expert_id !== $actorId || $mission->ended_at !== null || ! $prior || (int) $prior->case_id !== (int) $case->id
                    || ! in_array($actorId, array_column($this->access->candidates($case, 'technical'), 'id'), true)
                    || ($mission->sourceDecision?->context['evidence_basis']['kind'] ?? null) !== 'existing'
                    || ! Visit::where('mission_id', $prior->id)->where('state', 'performed')->whereNotNull('performed_at')->exists()) {
                    throw new DomainException('A qualified review mission with reusable prior physical evidence is required.');
                }
                $engineInput += ['mission_id' => (int) $mission->id];
                $assignee = $actorId;
                $missionId = (int) $mission->id;
            } elseif ($action === 'issue_certificate') {
                app(ResultService::class)->issuePending($case, $run, $actorId, $key);
                Operations::record($case, $run, $step, $actorId, 'review.action', $key, $fingerprint, ['action' => $action]);

                return $case->refresh();
            } elseif ($action === 'final_reject') {
                $engineInput['closure_reason'] = 'rejected';
            } elseif ($action === 'finish_appraisal') {
                $engineInput += ['closure_reason' => 'appraised_only', 'certificate_id' => (int) $case->current_certificate_id];
            }
            ReviewWork::advance($case, $run, $step, $actorId, $action, $key, $engineInput, $assignee ?: null, $missionId);
            Operations::record($case, $run, $step, $actorId, 'review.action', $key, $fingerprint, ['action' => $action, 'mission_id' => $missionId]);

            return $case->refresh();
        }, 3);
    }

    public static function evidenceMission(ReviewMission $mission): ?ReviewMission
    {
        $id = $mission->sourceDecision?->context['evidence_basis']['mission_id'] ?? $mission->source_mission_id;

        return $id ? ReviewMission::where('case_id', $mission->case_id)->where('run_id', $mission->run_id)->find($id) : null;
    }
}
