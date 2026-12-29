<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\FormAnswer;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Review\ReportService;
use Cheft\Appraisal\Review\ReviewRuntime;
use Cheft\Appraisal\Review\SignatureChallenges;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class ReportServiceTest extends IsolatedDatabaseTestCase
{
    private ReportService $reports;

    private ReportAuthorizer $authorizer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Schema::table('users', function (Blueprint $t): void {
            $t->string('mobile')->nullable();
            $t->timestamp('mobile_verified_at')->nullable();
            $t->timestamp('restricted_at')->nullable();
        });
        DB::table('users')->insert(['id' => 3, 'name' => 'Other expert']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = new ReportAuthorizer;
        $access = new CaseAccess($this->authorizer);
        app()->instance(CaseAccess::class, $access);
        $this->reports = new ReportService($access);
        // Runs the real preparation contract only; no SMS, gateway or application bootstrap.
        app()->instance(SignatureChallenges::class, new class
        {
            public ?array $prepared = null;

            public function request(int $caseId, string $kind, int $reportId, int $actorId, string $sessionId, callable $prepare): SignatureChallenge
            {
                return DB::transaction(function () use ($caseId, $prepare): SignatureChallenge {
                    $this->prepared = $prepare(CaseFile::query()->lockForUpdate()->findOrFail($caseId));

                    return new SignatureChallenge;
                });
            }
        });
    }

    private function graph(bool $visit = true): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'report-test', 'name' => 'Report test']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published',
            'runtime_contract' => ReviewRuntime::CONTRACT, 'policy_snapshot' => json_encode(['entry_step_code' => 'report.draft', 'supervisor_id' => 1]), 'published_at' => self::TIME]);
        $definition = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'report.draft', 'phase_code' => 'technical',
            'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'ravi.review', 'policy' => '{}']);
        $artwork = $this->insert('appraisal_artworks', ['public_id' => 'report-artwork', 'category_id' => 1, 'display_title' => 'Painting']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'expert']);
        $formId = $form;
        $field = $this->insert('appraisal_fields', ['code' => 'inspection', 'label' => 'Inspection', 'type' => 'textarea', 'options' => '[]', 'validation' => '{"max_length":1000}']);
        $this->insert('appraisal_form_fields', ['form_id' => $formId, 'field_id' => $field, 'required' => true]);
        $snapshot = FormSchema::forForm(Form::findOrFail($formId));
        $case = $this->insert('appraisal_cases', ['tracking' => 'REPORT-CASE', 'user_id' => 2, 'artwork_id' => $artwork, 'category_id' => 1,
            'applicant_form_id' => $formId, 'expert_form_id' => $formId, 'initial_workflow_version_id' => $version, 'supervisor_id' => 1]);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1,
            'title' => 'Painting', 'declared_price_known' => true, 'declared_value_rial' => 100000, 'state' => 'submitted', 'submitted_at' => self::TIME, 'prepared_at' => self::TIME]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'report-run']);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId,
            'submission_id' => $submission, 'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Review', 'assigned_at' => self::TIME]);
        $step = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $definition, 'workflow_version_id' => $version,
            'mission_id' => $mission, 'assigned_to' => 1, 'followup_user_id' => 1, 'waiting_party' => 'expert', 'entered_at' => self::TIME, 'creation_key' => 'report-origin']);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run, 'current_submission_id' => $submission]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $step]);
        $this->insert('appraisal_category_experts', ['category_id' => 1, 'user_id' => 1, 'added_by' => 1, 'active' => true]);
        if ($visit) {
            $this->insert('appraisal_visits', ['mission_id' => $mission, 'run_id' => $run, 'sequence_no' => 1,
                'method' => 'onsite', 'state' => 'performed', 'performed_at' => self::TIME, 'evidence_note' => 'Actual inspection']);
        }

        return compact('case', 'run', 'step', 'mission', 'submission', 'formId', 'snapshot');
    }

    private function save(array $g, array $input = [], string $key = 'report:save', int $actor = 1): ReportVersion
    {
        return $this->reports->saveDraft($g['case'], $actor, (int) WorkflowRun::findOrFail($g['run'])->lock_version,
            (int) StepInstance::findOrFail($g['step'])->lock_version, $key, $input + ['form_token' => FormSchema::token(FormSchema::forForm(Form::findOrFail($g['formId']))), 'answers' => []]);
    }

    private function complete(array $g): ReportVersion
    {
        return $this->save($g, ['answers' => ['inspection' => 'Materials and provenance examined'], 'conclusion' => 'positive',
            'authenticity_result' => 'authentic', 'valuation_rial' => '2000000', 'public_note' => 'Authentic painting']);
    }

    public function test_first_report_uses_the_mission_form_even_after_it_is_deleted_from_the_bank(): void
    {
        $g = $this->graph();
        (new DefinitionEditor($this->authorizer))->deleteForm($g['formId'], 1);
        self::assertNull(Form::find($g['formId']));
        $report = $this->reports->saveDraft($g['case'], 1, 0, 0, 'report:deleted-form', [
            'form_token' => FormSchema::token($g['snapshot']), 'answers' => ['inspection' => 'Assigned work completed'],
            'conclusion' => 'positive', 'authenticity_result' => 'authentic', 'valuation_rial' => 1000000,
        ]);
        self::assertSame($g['mission'], (int) $report->mission_id);
        self::assertSame($g['formId'], (int) $report->form_id);
        self::assertSame(1, (int) $report->author_id);
        self::assertSame(['inspection' => 'Assigned work completed'], $report->answers);
        self::assertSame($g['snapshot'], $report->answer_schema);
        self::assertTrue(Form::withTrashed()->findOrFail($g['formId'])->trashed());
    }

    public function test_first_report_save_rejects_a_form_changed_since_the_expert_opened_it(): void
    {
        $g = $this->graph();
        $displayed = FormSchema::token(FormSchema::forForm(Form::findOrFail($g['formId'])));
        $field = Field::where('code', 'inspection')->firstOrFail();
        $field->fill(['unit' => 'new unit'])->save();
        try {
            $this->save($g, ['form_token' => $displayed, 'answers' => ['inspection' => 'Old displayed form']], 'report:stale-form');
            self::fail('A stale form must not silently acquire a new unit.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('form_token', $error->errors());
            self::assertSame(0, ReportVersion::count());
            self::assertSame(0, DB::table('appraisal_form_answers')->count());
        }
    }

    private function request(array $g, ReportVersion $report): SignatureChallenge
    {
        return $this->reports->requestSignature($g['case'], (int) $report->id, 1, 'test-session',
            (int) WorkflowRun::findOrFail($g['run'])->lock_version, (int) StepInstance::findOrFail($g['step'])->lock_version);
    }

    public function test_partial_draft_stores_response_metadata_and_save_replay_does_not_duplicate_or_bump(): void
    {
        $g = $this->graph();
        $report = $this->save($g);
        self::assertSame($g['snapshot'], $report->answer_schema);
        self::assertSame([], $report->answers);
        self::assertNull($report->conclusion);
        self::assertSame('in_progress', $report->mission->state);
        self::assertSame(1, (int) WorkflowRun::findOrFail($g['run'])->lock_version);
        self::assertSame($report->id, $this->save($g)->id);
        self::assertSame(1, ReportVersion::count());
        self::assertSame(1, (int) WorkflowRun::findOrFail($g['run'])->lock_version);
        $this->expectException(ValidationException::class);
        $this->request($g, $report);
    }

    public function test_final_prepare_binds_complete_document_and_normalizes_money(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        $token = $this->reports->documentToken($report);
        $this->request($g, $report);
        $prepared = app(SignatureChallenges::class)->prepared;
        self::assertSame($token, $prepared['digest']);
        self::assertSame($g['mission'], $prepared['capacity']['mission_id']);
        self::assertSame(2000000, $report->valuation_rial);
        self::assertSame('draft', $report->refresh()->state);
        self::assertSame('report.draft', StepInstance::findOrFail($g['step'])->definition->code);
    }

    public function test_existing_draft_requires_current_document_token_and_stale_save_leaves_content_untouched(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        $old = $this->reports->documentToken($report);
        $updated = $this->save($g, ['report_id' => $report->id, 'document_token' => $old,
            'answers' => ['inspection' => 'Updated physical inspection']], 'report:update');
        self::assertNotSame($old, $this->reports->documentToken($updated));
        try {
            $this->save($g, ['report_id' => $report->id, 'document_token' => $old, 'answers' => ['inspection' => 'Stale content']], 'report:stale');
            self::fail('A stale document token must not overwrite current work.');
        } catch (ValidationException) {
            self::assertSame('Updated physical inspection', $report->refresh()->answers['inspection']);
            self::assertSame(2, (int) WorkflowRun::findOrFail($g['run'])->lock_version);
        }
    }

    public function test_wrong_expert_and_revoked_qualification_cannot_edit_or_request_signature(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        try {
            $this->save($g, [], 'report:wrong-expert', 3);
            self::fail('Only the assigned expert can edit.');
        } catch (DomainException|AuthorizationException) {
            self::assertSame(1, ReportVersion::count());
        }
        DB::table('appraisal_category_experts')->where('user_id', 1)->update(['active' => false]);
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }

    public function test_a_physical_inspection_is_mandatory_for_an_initial_mission(): void
    {
        $g = $this->graph(false);
        $report = $this->complete($g);
        self::assertSame('draft', $report->state);
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }

    public function test_draft_is_editable_through_visit_stages_without_advancing_or_changing_the_step_assignee(): void
    {
        $g = $this->graph(false);
        $step = StepInstance::findOrFail($g['step']);
        $report = null;
        foreach (ReportService::DRAFT_STEPS as $index => $code) {
            DB::table('appraisal_workflow_steps')->where('id', $step->step_definition_id)->update(['code' => $code]);
            DB::table('appraisal_step_instances')->where('id', $step->id)->update(['assigned_to' => $code === 'report.draft' ? 1 : 3]);
            $input = ['answers' => ['inspection' => 'Draft '.$index]];
            if ($report) {
                $input += ['report_id' => $report->id, 'document_token' => $this->reports->documentToken($report)];
            }
            $report = $this->save($g, $input, 'report:early:'.$index);
            self::assertSame('Draft '.$index, $report->answers['inspection']);
            self::assertSame('draft', $report->state);
            self::assertSame($code, $step->refresh()->definition->code);
            self::assertSame($code === 'report.draft' ? 1 : 3, (int) $step->assigned_to);
            self::assertSame(1, ReportVersion::count());
            try {
                $this->request($g, $report);
                self::fail('An early or uninspected draft cannot be signed.');
            } catch (DomainException) {
                self::assertNull(app(SignatureChallenges::class)->prepared);
            }
        }
    }

    public function test_early_draft_still_requires_the_qualified_mission_expert_and_active_work(): void
    {
        $g = $this->graph(false);
        $step = StepInstance::findOrFail($g['step']);
        DB::table('appraisal_workflow_steps')->where('id', $step->step_definition_id)->update(['code' => 'technical.documents_review']);
        foreach (['other_expert', 'unqualified', 'paused', 'held'] as $attempt) {
            DB::table('appraisal_category_experts')->where('user_id', 1)->update(['active' => $attempt !== 'unqualified']);
            DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => $attempt === 'paused' ? 'paused' : 'active']);
            if ($attempt === 'held') {
                $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'information', 'scope' => 'main_service', 'reason' => 'Awaiting evidence', 'opened_at' => self::TIME]);
            }
            try {
                $this->save($g, [], 'report:denied:'.$attempt, $attempt === 'other_expert' ? 3 : 1);
                self::fail('Unauthorized early draft must be rejected.');
            } catch (DomainException|AuthorizationException) {
                self::assertSame(0, ReportVersion::count());
            }
        }
    }

    public function test_held_or_paused_run_cannot_issue_signature_challenge(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        $this->insert('appraisal_holds', ['run_id' => $g['run'], 'created_by' => 1, 'kind' => 'information', 'scope' => 'main_service',
            'reason' => 'Awaiting evidence', 'opened_at' => self::TIME]);
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }

    public function test_positive_requires_authenticity_and_positive_price_and_negative_requires_public_reason(): void
    {
        $g = $this->graph();
        $report = $this->save($g, ['answers' => ['inspection' => 'Examined'], 'conclusion' => 'positive', 'authenticity_result' => 'inauthentic', 'valuation_rial' => 0]);
        self::assertSame('not_authentic', $report->authenticity_result);
        try {
            $this->request($g, $report);
            self::fail('An inauthentic zero-value positive result cannot be signed.');
        } catch (ValidationException) {
            self::assertSame('draft', $report->refresh()->state);
        }
        $report = $this->save($g, ['report_id' => $report->id, 'document_token' => $this->reports->documentToken($report),
            'answers' => ['inspection' => 'Examined'], 'conclusion' => 'negative', 'authenticity_result' => 'undetermined', 'public_note' => '   '], 'report:negative');
        $this->expectException(ValidationException::class);
        $this->request($g, $report);
    }

    public function test_changed_pinned_evidence_or_report_content_requires_resave_before_signature(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        DB::table('appraisal_report_versions')->where('id', $report->id)->update(['internal_note' => 'Changed outside draft command']);
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }

    public function test_stale_work_versions_and_unknown_form_keys_cannot_write_reports(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        try {
            $this->reports->saveDraft($g['case'], 1, 0, 0, 'report:old-version', ['form_token' => FormSchema::token($report->answer_schema), 'answers' => []]);
            self::fail('Stale workflow versions must be rejected.');
        } catch (ValidationException) {
            self::assertSame(1, ReportVersion::count());
        }
        $this->expectException(ValidationException::class);
        $this->save($g, ['report_id' => $report->id, 'document_token' => $this->reports->documentToken($report), 'answers' => ['unknown_field' => 'Value']], 'report:unknown');
    }

    public function test_replay_rechecks_current_permissions_instead_of_granting_a_historical_bypass(): void
    {
        $g = $this->graph();
        $this->save($g);
        $this->authorizer->denied[] = '1:appraisal.technical.review';
        $this->expectException(AuthorizationException::class);
        $this->save($g);
    }

    public function test_a_reasoned_negative_result_can_be_prepared_without_certificate_or_final_closure(): void
    {
        $g = $this->graph();
        $report = $this->save($g, ['answers' => ['inspection' => 'The material did not match the attributed period'],
            'conclusion' => 'negative', 'authenticity_result' => 'not_authentic', 'public_note' => 'Attributed period could not be confirmed']);
        $this->request($g, $report);
        self::assertSame($this->reports->documentToken($report), app(SignatureChallenges::class)->prepared['digest']);
        self::assertSame('active', WorkflowRun::findOrFail($g['run'])->lifecycle);
        self::assertSame(0, DB::table('appraisal_certificates')->count());
    }

    public function test_a_re_review_can_reuse_a_real_prior_visit_only_with_a_reasoned_same_case_decision(): void
    {
        $g = $this->graph();
        DB::table('appraisal_review_missions')->where('id', $g['mission'])->update(['state' => 'completed', 'ended_at' => self::TIME]);
        $decision = $this->insert('appraisal_decisions', ['case_id' => $g['case'], 'run_id' => $g['run'], 'step_instance_id' => $g['step'], 'actor_id' => 1,
            'type' => 'review.reassign_technical', 'reason' => 'Independent second opinion', 'context' => json_encode(['evidence_basis' => ['kind' => 'existing', 'reason' => 'Previous physical evidence remains adequate']]),
            'decided_at' => self::TIME, 'operation_key' => 'report:reassign']);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $g['case'], 'run_id' => $g['run'], 'category_id' => 1, 'form_id' => $g['formId'],
            'submission_id' => $g['submission'], 'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 2, 'reason' => 'Independent second opinion',
            'assigned_at' => self::TIME, 'source_mission_id' => $g['mission'], 'source_decision_id' => $decision]);
        DB::table('appraisal_step_instances')->where('id', $g['step'])->update(['mission_id' => $mission]);
        $report = $this->complete($g);
        self::assertSame($mission, (int) $report->mission_id);
        $this->request($g, $report);
        self::assertSame($this->reports->documentToken($report), app(SignatureChallenges::class)->prepared['digest']);
        DB::table('appraisal_decisions')->where('id', $decision)->update(['context' => json_encode(['evidence_basis' => ['kind' => 'existing', 'reason' => '']])]);
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }

    public function test_a_signed_document_cannot_be_overwritten_even_by_a_stale_model_instance(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        $stale = ReportVersion::findOrFail($report->id);
        DB::table('appraisal_report_versions')->where('id', $report->id)->update(['state' => 'signed', 'signed_at' => self::TIME]);
        try {
            $stale->forceFill(['public_note' => 'Changed after signing'])->save();
            self::fail('Signed content is immutable even for stale model instances.');
        } catch (\LogicException) {
            self::assertSame('Materials and provenance examined', $stale->refresh()->answers['inspection']);
        }
        $answer = FormAnswer::where('report_version_id', $report->id)->firstOrFail();
        try {
            $answer->value = 'Changed after signing';
            $answer->save();
            self::fail('Signed answer rows are immutable.');
        } catch (DomainException) {
            self::assertSame('Materials and provenance examined', $report->fresh()->answers['inspection']);
        }
        $this->expectException(DomainException::class);
        $this->save($g, ['report_id' => $report->id, 'document_token' => $this->reports->documentToken($report)], 'report:signed-change');
    }

    public function test_historical_digest_uses_the_mission_submission_and_cannot_sign_against_a_replaced_current_submission(): void
    {
        $g = $this->graph();
        $report = $this->complete($g);
        $digest = $this->reports->documentToken($report);
        $replacement = $this->insert('appraisal_applicant_submissions', ['case_id' => $g['case'], 'form_id' => $g['formId'], 'version_no' => 2,
            'title' => 'Changed evidence', 'declared_price_known' => true, 'declared_value_rial' => 999999,
            'state' => 'submitted', 'submitted_at' => self::TIME, 'prepared_at' => self::TIME]);
        DB::table('appraisal_cases')->where('id', $g['case'])->update(['current_submission_id' => $replacement]);
        self::assertSame($digest, $this->reports->documentToken($report));
        $this->expectException(DomainException::class);
        $this->request($g, $report);
    }
}

final class ReportAuthorizer implements WorkflowAuthorizer
{
    public array $denied = [];

    public function knownAbility(string $ability): bool
    {
        return str_starts_with($ability, 'appraisal.');
    }

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if (in_array($actorId.':'.$ability, $this->denied, true)) {
            throw new AuthorizationException;
        }
    }
}
