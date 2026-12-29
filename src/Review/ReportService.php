<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Forms\AnswerStore;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Only the currently assigned qualified expert may edit and attest their pinned evidence. */
final class ReportService
{
    public const DRAFT_STEPS = [
        'technical.documents_review', 'visit.method_selection', 'visit.customer_quote',
        'visit.customer_fee_due', 'custody.awaiting_receipt', 'visit.scheduling',
        'visit.physical_review', 'report.draft',
    ];

    public function __construct(private readonly CaseAccess $access) {}

    public function saveDraft(int $caseId, int $actorId, int $expectedRunVersion, int $expectedStepVersion, string $operationKey, array $input): ReportVersion
    {
        Operations::key($operationKey);
        if (array_diff(array_keys($input), ['answers', ...DocumentContent::FIELDS, 'report_id', 'document_token', 'form_token'])) {
            throw ValidationException::withMessages(['input' => 'Unknown report fields are not accepted.']);
        }
        $validated = Validator::make($input, [
            'answers' => ['present', 'array'], 'report_id' => ['nullable', 'integer', 'min:1'],
            'document_token' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'form_token' => ['required', 'string', 'size:64'],
        ])->validate();
        $content = DocumentContent::validate(array_intersect_key($input, array_flip(DocumentContent::FIELDS)), false);
        $fingerprint = Operations::fingerprint(['case_id' => $caseId, 'actor_id' => $actorId, 'input' => $input]);

        return DB::transaction(function () use ($caseId, $actorId, $expectedRunVersion, $expectedStepVersion, $operationKey, $validated, $content, $fingerprint): ReportVersion {
            [$case, $run, $step] = ReviewWork::lock($caseId);
            if ($event = Operations::replay($case, $operationKey, $fingerprint)) {
                $report = ReportVersion::where('case_id', $case->id)->where('run_id', $run->id)->findOrFail($event->data['result']['report_id'] ?? null);
                $this->authorizeReplay($case, $report, $actorId);

                return $report;
            }
            ReviewWork::active($case, $run, $step, self::DRAFT_STEPS);
            Operations::expect($run->lock_version, $expectedRunVersion, 'run');
            Operations::expect($step->lock_version, $expectedStepVersion, 'step');
            $mission = $this->mission($case, $run, $step, $actorId, forSignature: false);
            $report = null;
            if (isset($validated['report_id'])) {
                $report = ReportVersion::where('mission_id', $mission->id)->where('case_id', $case->id)->where('run_id', $run->id)
                    ->lockForUpdate()->findOrFail($validated['report_id']);
                $this->draft($report, $actorId);
                if (! isset($validated['document_token']) || ! hash_equals($this->documentToken($report), $validated['document_token'])) {
                    throw ValidationException::withMessages(['document_token' => 'The report changed; reload before saving.']);
                }
            } elseif (isset($validated['document_token'])) {
                throw ValidationException::withMessages(['document_token' => 'A document token requires its report.']);
            } elseif ($mission->reports()->where('state', 'draft')->exists() || $mission->reports()->whereNotNull('signed_at')->exists()) {
                throw new DomainException('Use the current draft or create an independent review mission.');
            }
            if (! $report) {
                $report = new ReportVersion([
                    'case_id' => $case->id, 'run_id' => $run->id, 'mission_id' => $mission->id,
                    'form_id' => $mission->form_id, 'author_id' => $actorId,
                    'version_no' => (int) $mission->reports()->max('version_no') + 1,
                ]);
            }
            $definition = $report->exists ? $report->answer_schema
                : FormSchema::forForm(Form::withTrashed()->lockForUpdate()->findOrFail($mission->form_id));
            if (! hash_equals(FormSchema::token($definition), $validated['form_token'])) {
                throw ValidationException::withMessages(['form_token' => __('appraisal::definitions.stale_editor')]);
            }
            $answers = (new FormSchema)->answers($definition, $validated['answers'], false);
            $report->forceFill($content + ['state' => 'draft'])->save();
            app(AnswerStore::class)->save($report, $definition, $answers);
            $report->forceFill(['content_digest' => $this->documentToken($report)])->save();
            $mission->forceFill(['state' => 'in_progress'])->save();
            $step->forceFill(['lock_version' => (int) $step->lock_version + 1])->save();
            Operations::bump($case, $run);
            Operations::record($case, $run, $step, $actorId, 'report.draft_saved', $operationKey, $fingerprint, ['report_id' => (int) $report->id]);

            return $report->refresh();
        }, 3);
    }

    public function requestSignature(int $caseId, int $reportId, int $actorId, string $sessionId, int $expectedRunVersion, int $expectedStepVersion): SignatureChallenge
    {
        return app(SignatureChallenges::class)->request($caseId, 'report', $reportId, $actorId, $sessionId,
            function (CaseFile $case) use ($reportId, $actorId, $expectedRunVersion, $expectedStepVersion): array {
                [$run, $step, $report, $mission] = $this->prepare($case, $reportId, $actorId);
                Operations::expect($run->lock_version, $expectedRunVersion, 'run');
                Operations::expect($step->lock_version, $expectedStepVersion, 'step');

                return $this->attestation($run, $step, $report, $mission);
            });
    }

    public function sign(int $caseId, int $reportId, int $actorId, string $sessionId, string $challengeId, string $code, string $operationKey): Signature
    {
        Operations::key($operationKey);
        $challenges = app(SignatureChallenges::class);
        $fingerprint = Operations::fingerprint(['case_id' => $caseId, 'report_id' => $reportId, 'actor_id' => $actorId,
            'challenge_id' => $challengeId, 'session_hash' => $challenges->sessionHash($sessionId), 'action' => 'report.sign']);
        $replay = DB::transaction(function () use ($caseId, $reportId, $actorId, $sessionId, $challengeId, $operationKey, $fingerprint, $challenges): ?Signature {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            if (! ($event = Operations::replay($case, $operationKey, $fingerprint))) {
                return null;
            }
            $report = ReportVersion::where('case_id', $case->id)->findOrFail($reportId);
            $this->authorizeReplay($case, $report, $actorId);
            $signature = Signature::where('report_id', $report->id)->where('challenge_id', $challengeId)->findOrFail($event->data['result']['signature_id'] ?? null);
            $challenges->authorizeReplay($signature, $actorId, $sessionId);
            if ($report->state !== 'signed' || $report->signed_at === null
                || ! hash_equals((string) $report->content_digest, $this->documentToken($report))
                || ! hash_equals((string) $signature->content_digest, (string) $report->content_digest)) {
                throw new DomainException('The finalized report no longer matches its signature.');
            }

            return $signature;
        }, 3);
        if ($replay) {
            return $replay;
        }

        return $challenges->confirm($caseId, 'report', $reportId, $actorId, $sessionId, $challengeId, $code,
            function (CaseFile $case) use ($reportId, $actorId): array {
                [$run, $step, $report, $mission] = $this->prepare($case, $reportId, $actorId);

                return $this->attestation($run, $step, $report, $mission);
            },
            function (Signature $signature) use ($caseId, $reportId, $actorId, $operationKey, $fingerprint): void {
                $report = ReportVersion::where('case_id', $caseId)->lockForUpdate()->findOrFail($reportId);
                $case = $report->caseFile;
                $run = $report->run;
                $step = $run->primaryStep;
                $report->forceFill(['state' => 'signed', 'signed_at' => $signature->signed_at, 'content_digest' => $signature->content_digest])->save();
                $report->mission->forceFill(['state' => 'completed', 'ended_at' => $signature->signed_at])->save();
                app(ResultService::class)->signedReport($report, $actorId, $operationKey);
                Operations::record($case->refresh(), $run->refresh(), $step, $actorId, 'report.signed', $operationKey, $fingerprint,
                    ['report_id' => (int) $report->id, 'signature_id' => (int) $signature->id]);
            });
    }

    /** This token changes when either draft content or its pinned evidence/assignment changes. */
    public function documentToken(ReportVersion $report): string
    {
        $mission = $report->mission()->firstOrFail();
        $submission = ApplicantSubmission::where('case_id', $report->case_id)->find($mission->submission_id);

        return DocumentContent::digest([
            'format' => 'ravi.report.v1', 'case_id' => (int) $report->case_id, 'run_id' => (int) $report->run_id,
            'report_id' => (int) $report->id, 'version_no' => (int) $report->version_no, 'mission_id' => (int) $report->mission_id,
            'author_id' => (int) $report->author_id, 'form_id' => (int) $report->form_id,
            'mission' => ['expert_id' => (int) $mission->expert_id, 'submission_id' => (int) $mission->submission_id,
                'category_id' => (int) $mission->category_id, 'source_mission_id' => $mission->source_mission_id,
                'source_decision_id' => $mission->source_decision_id, 'evidence_basis' => $mission->sourceDecision?->context['evidence_basis'] ?? null, 'reason' => $mission->reason],
            'submission' => $submission ? [
                'attributes' => array_intersect_key($submission->getAttributes(), array_flip(['id', 'case_id', 'form_id', 'version_no', 'title', 'capacity', 'declared_price_known', 'declared_value_rial', 'prepared_at', 'submitted_at'])),
                'answers' => $submission->answers, 'fields' => $submission->answer_schema,
            ] : null,
            'answer_schema' => $report->answer_schema, 'answers' => $report->answers,
            ...array_intersect_key($report->attributesToArray(), array_flip(DocumentContent::FIELDS)),
        ]);
    }

    private function prepare(CaseFile $case, int $reportId, int $actorId): array
    {
        $run = WorkflowRun::where('case_id', $case->id)->lockForUpdate()->findOrFail($case->main_run_id);
        $step = StepInstance::where('run_id', $run->id)->lockForUpdate()->findOrFail($run->primary_step_instance_id);
        ReviewWork::active($case, $run, $step, ['report.draft']);
        $mission = $this->mission($case, $run, $step, $actorId);
        $report = ReportVersion::where('case_id', $case->id)->where('run_id', $run->id)->where('mission_id', $mission->id)->lockForUpdate()->findOrFail($reportId);
        $this->draft($report, $actorId);
        (new FormSchema)->answers($report->answer_schema, $report->answers, true);
        DocumentContent::validate(array_intersect_key($report->attributesToArray(), array_flip(DocumentContent::FIELDS)), true);
        if (! hash_equals((string) $report->content_digest, $this->documentToken($report))) {
            throw new DomainException('The report content or pinned evidence changed; save before signing.');
        }

        return [$run, $step, $report, $mission];
    }

    private function mission(CaseFile $case, WorkflowRun $run, StepInstance $step, int $actorId, bool $forSignature = true): ReviewMission
    {
        ReviewWork::staff($case, $step, $actorId, 'appraisal.technical.review', assigned: $forSignature);
        if (! $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case, $step)) {
            throw new AuthorizationException('Advancing technical work is not permitted.');
        }
        $mission = ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->lockForUpdate()->findOrFail($step->mission_id);
        if (($forSignature && (int) $step->assigned_to !== $actorId) || (int) $mission->expert_id !== $actorId || (int) $mission->category_id !== (int) $case->category_id
            || (int) $mission->submission_id !== (int) $case->current_submission_id || (int) $mission->form_id !== (int) $case->expert_form_id
            || ! in_array($mission->state, ['assigned', 'in_progress'], true) || $mission->ended_at !== null
            || ! CategoryExpert::where('category_id', $case->category_id)->where('user_id', $actorId)->where('active', true)->exists()) {
            throw new DomainException('An active assigned qualified mission pinned to this case is required.');
        }
        $submission = $case->currentSubmission;
        if (! $submission || $submission->state !== 'submitted' || $submission->submitted_at === null
            || (int) $submission->case_id !== (int) $case->id || $mission->form->scope !== 'expert') {
            throw new DomainException('Submitted evidence and the pinned expert form are required.');
        }
        if (! $forSignature) {
            return $mission;
        }
        $visited = Visit::where('mission_id', $mission->id)->where('run_id', $run->id)->where('state', 'performed')->whereNotNull('performed_at')->exists();
        $sourceDecision = $mission->sourceDecision;
        $basis = $sourceDecision?->context['evidence_basis'] ?? null;
        $prior = $mission->sourceMission;
        $evidenceMission = is_array($basis) && isset($basis['mission_id'])
            ? ReviewMission::where('case_id', $case->id)->where('run_id', $run->id)->find($basis['mission_id']) : $prior;
        $reuse = $prior && $mission->source_decision_id && (int) $prior->case_id === (int) $case->id && (int) $prior->run_id === (int) $run->id
            && $evidenceMission && (int) $evidenceMission->case_id === (int) $case->id && (int) $evidenceMission->run_id === (int) $run->id
            && (int) $evidenceMission->submission_id === (int) $mission->submission_id
            && (int) $sourceDecision?->case_id === (int) $case->id && (int) $sourceDecision?->run_id === (int) $run->id
            && is_array($basis) && ($basis['kind'] ?? null) === 'existing' && is_string($basis['reason'] ?? null) && trim($basis['reason']) !== ''
            && Visit::where('mission_id', $evidenceMission->id)->where('run_id', $run->id)->where('state', 'performed')->whereNotNull('performed_at')->exists();
        if (! $visited && ! $reuse) {
            throw new DomainException('A performed physical review or justified existing review evidence is required.');
        }

        return $mission;
    }

    private function draft(ReportVersion $report, int $actorId): void
    {
        if ($report->state !== 'draft' || $report->signed_at !== null || $report->signature()->exists()
            || (int) $report->author_id !== $actorId || (int) $report->form_id !== (int) $report->mission->form_id) {
            throw new DomainException('Only the author may edit or sign their current unsigned draft.');
        }
    }

    private function authorizeReplay(CaseFile $case, ReportVersion $report, int $actorId): void
    {
        $this->access->authorizeStaff($actorId, 'appraisal.technical.review', $case);
        if ((int) $report->author_id !== $actorId || ! $this->access->isAllowed($actorId, 'appraisal.workflow.advance', $case)
            || ! CategoryExpert::where('category_id', $case->category_id)->where('user_id', $actorId)->where('active', true)->exists()) {
            throw new AuthorizationException('Only the authorized original expert may replay this operation.');
        }
    }

    private function attestation(WorkflowRun $run, StepInstance $step, ReportVersion $report, ReviewMission $mission): array
    {
        return ['digest' => $this->documentToken($report), 'capacity' => [
            'run_id' => (int) $run->id, 'step_id' => (int) $step->id, 'mission_id' => (int) $mission->id,
            'submission_id' => (int) $mission->submission_id, 'form_id' => (int) $report->form_id, 'author_id' => (int) $report->author_id,
        ]];
    }
}
