<?php

namespace Cheft\Appraisal\Review;

use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Workflow\ExecutionContext;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Signed opinions are evidence, not final rejection authority. */
final class ResultService
{
    public function __construct(private readonly CaseAccess $access) {}

    public function signedReport(ReportVersion $report, int $actorId, string $operationKey): void
    {
        $this->transactionRequired();
        [$case, $run, $step] = ReviewWork::lock((int) $report->case_id);
        ReviewWork::active($case, $run, $step, ['report.draft']);
        $this->assertSigned($report);
        $input = ['report_id' => (int) $report->id, 'reason' => $report->public_note ?: 'Signed technical result'];
        $action = $report->conclusion === 'negative' ? 'sign_negative' : 'sign_positive';
        if ($this->conflicts($run)) {
            $action = 'sign_conflict';
        } elseif ($report->conclusion === 'positive') {
            if ($this->blockedIssuance($case, $run)) {
                $action = 'sign_conflict';
            } else {
                $input['certificate_id'] = (int) $this->issue($case, $run, $report)->id;
            }
        } else {
            $input['appeal_until'] = now()->addHours((int) $run->definition->policy_snapshot['appeal_hours'])->toIso8601String();
        }
        ReviewWork::advance($case, $run, $step, $actorId, $action, $operationKey, $input);
    }

    public function signedMinutes(CommissionMinutes $minutes, int $actorId, string $operationKey): void
    {
        $this->transactionRequired();
        $commission = $minutes->commission;
        [$case, $run, $step] = ReviewWork::lock((int) $commission->case_id);
        ReviewWork::active($case, $run, $step, ['commission.minutes']);
        $this->currentMinutes($minutes, $run, $step, $actorId);
        $this->assertSigned($minutes);
        $input = ['minutes_id' => (int) $minutes->id, 'commission_id' => (int) $commission->id, 'reason' => $minutes->body];
        $action = $minutes->conclusion === 'positive' ? 'minutes_positive' : 'minutes_negative';
        if ($minutes->conclusion === 'positive') {
            if ($this->blockedIssuance($case, $run)) {
                $action = 'minutes_conflict';
            } else {
                $input['certificate_id'] = (int) $this->issue($case, $run, $minutes)->id;
            }
        } else {
            $input['appeal_until'] = now()->addHours((int) $run->definition->policy_snapshot['appeal_hours'])->toIso8601String();
        }
        ReviewWork::advance($case, $run, $step, $actorId, $action, $operationKey, $input);
    }

    /** Called only by the explicit supervisor command after a temporary issuance blocker clears. */
    public function issuePending(CaseFile $case, WorkflowRun $run, int $actorId, string $key): void
    {
        $this->transactionRequired();
        ReviewWork::active($case, $run, $run->primaryStep, ['technical.result_review']);
        $source = Decision::where('run_id', $run->id)->whereIn('type', ['review.sign_conflict', 'review.minutes_conflict'])->latest('id')->firstOrFail();
        $document = $source->source_minutes_id ? CommissionMinutes::findOrFail($source->source_minutes_id) : ReportVersion::findOrFail($source->source_report_id);
        if ($document instanceof ReportVersion && $this->conflicts($run)) {
            throw new DomainException('Conflicting signed expert results require a commission result.');
        }
        $certificate = $this->issue($case, $run, $document);
        $step = $run->primaryStep;
        ReviewWork::advance($case, $run, $step, $actorId, 'issue_certificate', $key,
            ['certificate_id' => (int) $certificate->id, 'report_id' => $certificate->report_id, 'minutes_id' => $certificate->minutes_id, 'reason' => 'Issuance blockers resolved']);
    }

    public function conflicts(WorkflowRun $run): bool
    {
        $minutes = CommissionMinutes::where('state', 'signed')->whereHas('commission', fn ($q) => $q->where('run_id', $run->id)->where('state', 'completed'))->latest('id')->first();
        $reports = ReportVersion::where('run_id', $run->id)->where('state', 'signed');
        if ($minutes) {
            $reports->whereHas('mission', fn ($q) => $q->where('source_decision_id', '>', $minutes->commission->source_decision_id));
        }
        $results = $reports->get()
            ->map(fn (ReportVersion $r): string => Operations::fingerprint([$r->conclusion, $r->authenticity_result, $r->valuation_rial]))->unique();
        if ($minutes) {
            $results->push(Operations::fingerprint([$minutes->conclusion, $minutes->authenticity_result, $minutes->valuation_rial]));
        }

        return $results->unique()->count() > 1;
    }

    public function blockedIssuance(CaseFile $case, WorkflowRun $run): bool
    {
        return Hold::where('run_id', $run->id)->whereNull('released_at')->where('scope', 'main_service')->exists()
            || ActionRequest::where('run_id', $run->id)->where('state', 'open')->exists()
            || Commission::where('run_id', $run->id)->whereIn('state', ['draft', 'active'])->exists()
            || ReviewMission::where('run_id', $run->id)->whereNull('ended_at')->exists()
            || CustodyDiscrepancy::whereNull('resolved_at')->whereHas('custodySession', fn ($q) => $q->where('artwork_id', $case->artwork_id))->exists();
    }

    /** A service request must use an actually signed result, not a manually linked certificate. */
    public function assertCertificate(Certificate $certificate, CaseFile $case, WorkflowRun $run): void
    {
        $report = $certificate->report_id ? ReportVersion::find($certificate->report_id) : null;
        $minutes = $certificate->minutes_id ? CommissionMinutes::find($certificate->minutes_id) : null;
        $document = $report ?? $minutes;
        if (! $document || (($certificate->report_id !== null) === ($certificate->minutes_id !== null))
            || (int) $certificate->case_id !== (int) $case->id || (int) $certificate->artwork_id !== (int) $case->artwork_id
            || (int) $case->current_certificate_id !== (int) $certificate->id || $certificate->status !== 'issued' || ! $certificate->issued_at
            || ($report && ((int) $report->case_id !== (int) $case->id || (int) $report->run_id !== (int) $run->id))
            || ($minutes && ((int) $minutes->commission->case_id !== (int) $case->id || (int) $minutes->commission->run_id !== (int) $run->id || $minutes->commission->state !== 'completed'))) {
            throw new DomainException('The certificate must originate from this completed appraisal.');
        }
        $this->assertSigned($document);
        $snapshot = $certificate->result_snapshot;
        if ($document->conclusion !== 'positive' || $document->authenticity_result !== 'authentic' || $document->valuation_rial < 1
            || (int) $certificate->valuation_rial !== (int) $document->valuation_rial
            || ($snapshot['format'] ?? null) !== 'ravi.certificate.v1' || ($snapshot['conclusion'] ?? null) !== 'positive'
            || ($snapshot['authenticity_result'] ?? null) !== 'authentic' || (int) ($snapshot['valuation_rial'] ?? 0) !== (int) $document->valuation_rial
            || ! is_string($snapshot['source_digest'] ?? null) || ! hash_equals($document->content_digest, $snapshot['source_digest'])) {
            throw new DomainException('The certificate must attest the exact authentic valued result.');
        }
    }

    public function validateTransition(ExecutionContext $context, string $action, array $input, Decision $decision): void
    {
        $case = $context->case;
        $run = $context->run;
        $step = $context->step;
        $actor = $context->actorId;
        $allowed = array_map(fn (array $edge): string => $edge[1], array_filter(ReviewRuntime::EDGES, fn (array $edge): bool => $edge[0] === $step->definition->code));
        if ($step->definition->code === 'technical.negative_decision') {
            $allowed[] = 'final_reject';
        }
        if ($step->definition->code === 'result.choice') {
            $allowed[] = 'finish_appraisal';
        }
        if (! in_array($action, $allowed, true)) {
            throw new DomainException('Unsupported review transition.');
        }
        if (in_array($action, ['technical_appeal', 'finish_appraisal'], true)) {
            $user = User::find($actor);
            if (! $this->access->owns($actor, $case) || ! $user || $user->isRestricted() || ! $user->mobile_verified_at) {
                throw new AuthorizationException;
            }
        } else {
            $ability = match ($action) {
                'sign_positive', 'sign_negative', 'sign_conflict', 'reuse_evidence' => 'appraisal.technical.review',
                'minutes_positive', 'minutes_negative', 'minutes_conflict' => 'appraisal.commissions.sign',
                'open_commission' => 'appraisal.commissions.manage', 'reassign_technical' => 'appraisal.cases.assign',
                'final_reject' => 'appraisal.cases.final_reject', 'issue_certificate' => 'appraisal.certificates.issue', default => 'appraisal.cases.reconsider',
            };
            ReviewWork::staff($case, $step, $actor, $ability, false);
        }
        if (str_starts_with($action, 'sign_')) {
            $report = ReportVersion::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['report_id'] ?? null);
            $this->assertSigned($report);
            if ((int) $report->mission_id !== (int) $step->mission_id || (int) $report->author_id !== $actor
                || (int) $step->assigned_to !== $actor
                || ! in_array($report->conclusion, $action === 'sign_conflict' ? ['positive', 'negative'] : [$action === 'sign_negative' ? 'negative' : 'positive'], true)
                || ($action === 'sign_negative' && $this->conflicts($run))) {
                throw new DomainException('A matching signed expert result is required.');
            }
        } elseif (str_starts_with($action, 'minutes_')) {
            $minutes = CommissionMinutes::findOrFail($input['minutes_id'] ?? null);
            $commission = $minutes->commission;
            $this->currentMinutes($minutes, $run, $step, $actor);
            $this->assertSigned($minutes);
            if ((int) $commission->case_id !== (int) $case->id || (int) $commission->run_id !== (int) $run->id || (int) $commission->chair_id !== $actor
                || $commission->state !== 'completed' || $minutes->conclusion !== ($action === 'minutes_negative' ? 'negative' : 'positive')) {
                throw new DomainException('A matching signed commission result is required.');
            }
        } elseif ($action === 'open_commission') {
            $commission = Commission::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['commission_id'] ?? null);
            if ((int) $commission->source_decision_id !== (int) $decision->id || $commission->state !== 'active') {
                throw new DomainException('The recorded commission mandate is required.');
            }
        } elseif ($action === 'reassign_technical') {
            $mission = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['mission_id'] ?? null);
            if ((int) $mission->source_decision_id !== (int) $decision->id || $mission->ended_at !== null || (int) $mission->submission_id !== (int) $case->current_submission_id) {
                throw new DomainException('A new pinned review mission is required.');
            }
        } elseif ($action === 'reuse_evidence') {
            $mission = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['mission_id'] ?? null);
            $prior = ReviewService::evidenceMission($mission);
            if ((int) $mission->id !== (int) $step->mission_id || (int) $mission->expert_id !== $actor || $mission->ended_at !== null || ! $prior
                || (int) $prior->case_id !== (int) $case->id || ($mission->sourceDecision?->context['evidence_basis']['kind'] ?? null) !== 'existing'
                || ! in_array($actor, array_column($this->access->candidates($case, 'technical'), 'id'), true)
                || ! Visit::where('mission_id', $prior->id)->where('state', 'performed')->whereNotNull('performed_at')->exists()) {
                throw new DomainException('A matching justified physical evidence reuse decision is required.');
            }
        } elseif ($action === 'technical_appeal') {
            $request = ActionRequest::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($input['action_request_id'] ?? null);
            $negative = self::negative($run);
            if ($request->type !== 'technical_appeal' || $request->state !== 'open' || (int) $request->requested_by !== $actor || (int) $request->origin_instance_id !== (int) $step->id
                || (int) $request->source_decision_id !== (int) $negative->id || now()->gt($negative->context['appeal_until'])) {
                throw new DomainException('The applicant appeal must match the current negative result and announced period.');
            }
        }
        if (in_array($action, ['sign_positive', 'minutes_positive', 'issue_certificate', 'finish_appraisal'], true)) {
            $certificate = Certificate::where('case_id', $case->id)->where('artwork_id', $case->artwork_id)->find($input['certificate_id'] ?? $case->current_certificate_id);
            if (! $certificate || $certificate->status !== 'issued' || (int) $case->current_certificate_id !== (int) $certificate->id) {
                throw new DomainException('A current valid certificate is required.');
            }
        }
        if ($action === 'final_reject') {
            $negative = self::negative($run);
            if (now()->lte($negative->context['appeal_until']) || $this->conflicts($run) || ActionRequest::where('run_id', $run->id)->where('type', 'technical_appeal')->where('state', 'open')->exists()) {
                throw new DomainException('The announced appeal period or an unresolved conflicting review prevents final rejection.');
            }
        }
    }

    public static function negative(WorkflowRun $run): Decision
    {
        return Decision::where('run_id', $run->id)->whereIn('type', ['review.sign_negative', 'review.minutes_negative'])->latest('id')->firstOrFail();
    }

    private function issue(CaseFile $case, WorkflowRun $run, ReportVersion|CommissionMinutes $document): Certificate
    {
        $this->transactionRequired();
        $this->assertSigned($document);
        if ($document->conclusion !== 'positive' || $document->authenticity_result !== 'authentic' || $document->valuation_rial < 1 || $this->blockedIssuance($case, $run)) {
            throw new DomainException('A complete uncontested signed positive result is required for issuance.');
        }
        $report = $document instanceof ReportVersion;
        if ($report && ((int) $document->case_id !== (int) $case->id || (int) $document->run_id !== (int) $run->id || $this->conflicts($run))
            || ! $report && ((int) $document->commission->case_id !== (int) $case->id || (int) $document->commission->run_id !== (int) $run->id || $document->commission->state !== 'completed')) {
            throw new DomainException('The certificate source is outside the current resolved appraisal.');
        }
        $key = 'review-certificate:'.($report ? 'report:' : 'minutes:').$document->id;
        if ($existing = Certificate::where('issuance_key', $key)->first()) {
            return $existing;
        }
        if ($case->current_certificate_id !== null) {
            throw new DomainException('Certificate replacement requires the separate correction workflow.');
        }
        $certificate = Certificate::create(['case_id' => $case->id, 'artwork_id' => $case->artwork_id,
            'version_no' => (int) Certificate::where('case_id', $case->id)->max('version_no') + 1,
            'number' => 'RAVI-'.strtoupper((string) Str::uuid()), 'report_id' => $report ? $document->id : null, 'minutes_id' => $report ? null : $document->id,
            'result_snapshot' => ['format' => 'ravi.certificate.v1', 'title' => $case->currentSubmission->title,
                'category_id' => (int) $case->category_id, 'category' => $case->category->name,
                'conclusion' => $document->conclusion, 'authenticity_result' => $document->authenticity_result,
                'valuation_rial' => $document->valuation_rial, 'public_note' => $report ? $document->public_note : null,
                'submission_id' => (int) $case->current_submission_id, 'source_digest' => $document->content_digest],
            'valuation_rial' => $document->valuation_rial, 'status' => 'issued', 'issued_at' => now(), 'issuance_key' => $key]);
        $case->forceFill(['current_certificate_id' => $certificate->id])->save();

        return $certificate;
    }

    private function assertSigned(ReportVersion|CommissionMinutes $document): void
    {
        $signature = $document->signature;
        $digest = $document instanceof ReportVersion ? app(ReportService::class)->documentToken($document) : app(CommissionService::class)->digest($document->commission, $document);
        if ($document->state !== 'signed' || ! $document->signed_at || ! $signature || ! is_string($document->content_digest)
            || ! hash_equals($document->content_digest, $digest) || ! hash_equals($signature->content_digest, $document->content_digest)
            || $signature->party !== ($document instanceof ReportVersion ? 'expert' : 'commission')
            || (int) $signature->user_id !== (int) ($document instanceof ReportVersion ? $document->author_id : $document->commission->chair_id)) {
            throw new DomainException('A valid signature bound to the exact finalized document is required.');
        }
    }

    private function currentMinutes(CommissionMinutes $minutes, WorkflowRun $run, StepInstance $step, int $actorId): void
    {
        $commission = $minutes->commission;
        $mandate = $commission->sourceDecision;
        if ((int) $commission->run_id !== (int) $run->id || (int) $commission->case_id !== (int) $run->case_id
            || (int) $commission->sequence_no !== (int) Commission::where('run_id', $run->id)->max('sequence_no')
            || (int) $minutes->version_no !== (int) $commission->minutes()->max('version_no')
            || (int) $commission->chair_id !== $actorId || (int) $step->assigned_to !== $actorId
            || ! $mandate || $mandate->type !== 'review.open_commission' || (int) $mandate->step_instance_id !== (int) $step->origin_instance_id) {
            throw new DomainException('Only the current commission mandate and its latest signed minutes can resolve this work.');
        }
    }

    private function transactionRequired(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new DomainException('Final results must be recorded atomically with their signature.');
        }
    }
}
