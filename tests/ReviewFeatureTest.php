<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SmsLog;
use App\Models\User;
use App\Sms\SmsManager;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Models\Next\ActionRequest;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Operations\CustodyService;
use Cheft\Appraisal\Operations\VisitService;
use Cheft\Appraisal\Operations\WithdrawalService;
use Cheft\Appraisal\Review\CommissionService;
use Cheft\Appraisal\Review\ReportService;
use Cheft\Appraisal\Review\ResultService;
use Cheft\Appraisal\Review\ReviewDefinitionFactory;
use Cheft\Appraisal\Review\ReviewService;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

/** Real module services and host authorization, ephemeral SQLite and a fake SMS boundary. */
final class ReviewFeatureTest extends TestCase
{
    use InteractsWithAccess;

    private User $manager;

    private User $applicant;

    private CategoryRecord $category;

    private ReviewSmsBoundary $sms;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:' || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Review integration tests require transaction-free in-memory SQLite.');
        }
        // There is no ambient rollback: OTP transport must occur after committed
        // business transactions and evidence migrations deliberately refuse rollback.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->sms = new ReviewSmsBoundary;
        app()->instance(SmsManager::class, $this->sms);
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now(), 'name' => 'Private Original Expert Identity']);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->category = CategoryRecord::create(['name' => 'Review painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'review_painting', [$this->category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $version = app(ReviewDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test-1'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Onsite', 'version' => 'test-1']);
        $publisher->publishWorkflow($version->id, $this->manager->id, true);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function technical(): CaseFile
    {
        $service = app(CaseService::class);
        $case = $service->create($this->applicant->id, $this->category->id, $this->key());
        $case = $service->saveDraft($case->id, $this->applicant->id, 0, $this->key(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Review artwork', 'capacity' => 'owner',
            'declared_price_known' => true, 'declared_value_rial' => 1000000, 'answers' => ['width' => 50]]);
        $case = $service->submit($case->id, $this->applicant->id, $case->lock_version, $this->key());
        $service->qualify($this->category->id, $this->manager->id, $this->manager->id, true);
        foreach (['ready_intake', 'assign_intake', 'approve', 'assign_technical'] as $action) {
            $case->refresh();
            $run = $case->mainRun;
            $step = $run->primaryStep;
            $case = $service->act($case->id, $this->manager->id, $action,
                str_starts_with($action, 'assign') ? ['assignee_id' => $this->manager->id, 'reason' => 'Assigned for integration test'] : [],
                $run->lock_version, $step->lock_version, $this->key());
        }

        return $case;
    }

    private function visit(CaseFile $case, string $action, array $input = [], bool $owner = false): mixed
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(VisitService::class)->act($case->id, $owner ? $this->applicant->id : $this->manager->id, $action, $input,
            $run->lock_version, $step->lock_version, $this->key());
    }

    private function inspected(?CaseFile $case = null): CaseFile
    {
        $case ??= $this->technical();
        $this->visit($case, 'request_visit', ['reason' => 'Physical inspection']);
        $this->visit($case, 'choose_onsite', [], true);
        $visit = $this->visit($case, 'offer_quote', ['base_rial' => 200000, 'adjustments' => [['amount_rial' => -200000, 'reason' => 'Already included in original service']],
            'billing_kind' => 'included', 'feasibility_note' => 'Access confirmed', 'terms' => 'Inspection included']);
        $this->visit($case, 'accept_quote', ['quote_id' => $visit->quotes()->reorder()->latest('version_no')->firstOrFail()->id], true);
        $this->visit($case, 'schedule_visit', ['scheduled_at' => now()->addDay()->toIso8601String()]);
        $this->travel(1)->days();
        $this->visit($case, 'perform_visit', ['performed_at' => now()->toIso8601String(), 'evidence_note' => 'Materials and provenance physically inspected']);

        return $case->refresh();
    }

    public function test_expert_form_and_draft_are_available_before_inspection_but_signing_waits_for_inspection(): void
    {
        $case = $this->technical();
        $url = route('appraisal.intake.show', ['case' => $case->id]);
        $this->actingAs($this->manager)->get($url)->assertOk()
            ->assertSee('name="answers[width]"', false)->assertSee(__('appraisal::review.early_draft_hint'));
        $report = $this->draft($case, extra: ['answers' => ['width' => 61]]);
        self::assertSame('technical.documents_review', $this->code($case));
        $codeUrl = route('appraisal.review.reports.code', ['case' => $case->id, 'report' => $report->id]);
        $this->get($url)->assertOk()->assertDontSee($codeUrl, false);
        try {
            $this->challenge($case, $report);
            self::fail('An early draft cannot request a signature.');
        } catch (DomainException) {
            self::assertSame(0, SignatureChallenge::count());
        }
        $this->actingAs($this->applicant)->get($url)->assertOk()
            ->assertDontSee('name="answers[width]"', false)->assertDontSee('Internal assessment detail');
        $case = $this->inspected($case);
        self::assertSame(61, $report->refresh()->answers['width']);
        self::assertSame(1, ReportVersion::where('case_id', $case->id)->count());
        $this->actingAs($this->manager)->get($url)->assertOk()->assertSee($codeUrl, false);
        $this->sign($case, $report);
        self::assertSame('signed', $report->refresh()->state);
    }

    private function draft(CaseFile $case, string $conclusion = 'positive', array $extra = []): ReportVersion
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(ReportService::class)->saveDraft($case->id, $this->manager->id, $run->lock_version, $step->lock_version, $this->key(), $extra + [
            'form_token' => FormSchema::token(FormSchema::forForm($case->expertForm)), 'answers' => ['width' => 50], 'conclusion' => $conclusion, 'authenticity_result' => $conclusion === 'positive' ? 'authentic' : 'not_authentic',
            'valuation_rial' => $conclusion === 'positive' ? 2000000 : null, 'public_note' => $conclusion === 'positive' ? 'Authentic painting' : 'The attributed period could not be confirmed',
            'internal_note' => 'Internal assessment detail',
        ]);
    }

    private function challenge(CaseFile $case, ReportVersion $report): SignatureChallenge
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(ReportService::class)->requestSignature($case->id, $report->id, $this->manager->id, 'review-session', $run->lock_version, $step->lock_version);
    }

    private function sign(CaseFile $case, ReportVersion $report, ?SignatureChallenge $challenge = null, ?string $key = null): Signature
    {
        $challenge ??= $this->challenge($case, $report);

        return app(ReportService::class)->sign($case->id, $report->id, $this->manager->id, 'review-session', $challenge->id, $this->sms->code($challenge->id), $key ?? $this->key());
    }

    private function review(CaseFile $case, string $action, array $input = [], bool $owner = false): CaseFile
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(ReviewService::class)->act($case->id, $owner ? $this->applicant->id : $this->manager->id, $action, $input,
            $run->lock_version, $step->lock_version, $this->key());
    }

    private function code(CaseFile $case): ?string
    {
        return $case->fresh()->mainRun->primaryStep?->definition->code;
    }

    private function receiveWithDiscrepancy(CaseFile $case): CustodyMovement
    {
        return app(CustodyService::class)->receive($case->id, $this->manager->id, $case->fresh()->mainRun->lock_version, $this->key(), [
            'occurred_at' => now()->toIso8601String(), 'location' => 'Review storage room',
            'giver' => ['name' => 'Synthetic applicant', 'reference' => 'REVIEW-OWNER'],
            'receiver' => ['name' => 'Synthetic custodian', 'reference' => 'REVIEW-CUSTODIAN'],
            'confirmation' => ['method' => 'signed_receipt', 'reference' => 'Synthetic archive receipt',
                'statement' => 'Actual receipt with the described condition recorded.', 'confirmed_at' => now()->toIso8601String()],
            'condition' => ['description' => 'A frame mark requires administrative review.', 'has_discrepancy' => true],
            'discrepancy_assignee_id' => $this->manager->id, 'discrepancy_description' => 'Resolve the recorded frame-condition discrepancy.',
        ]);
    }

    public function test_a_signed_positive_result_waits_for_discrepancy_resolution_then_issues_once(): void
    {
        $case = $this->inspected();
        $receipt = $this->receiveWithDiscrepancy($case);
        $report = $this->draft($case);
        $this->sign($case, $report);
        self::assertSame('technical.result_review', $this->code($case));
        self::assertSame('signed', $report->refresh()->state);
        self::assertSame(0, Certificate::count());
        $discrepancy = CustodyDiscrepancy::where('custody_session_id', $receipt->custody_session_id)->firstOrFail();
        try {
            $this->review($case, 'issue_certificate', ['reason' => 'The discrepancy is still unresolved']);
            self::fail('An unresolved custody discrepancy must prevent certificate issuance.');
        } catch (DomainException) {
            self::assertSame(0, Certificate::count());
        }
        app(CustodyService::class)->resolveDiscrepancy($discrepancy->id, $this->manager->id,
            $case->fresh()->mainRun->lock_version, $this->key(), 'Recorded condition reconciled with the signed receipt.');
        $case = $this->review($case, 'issue_certificate', ['reason' => 'The only issuance blocker has been resolved']);
        self::assertSame('result.choice', $this->code($case));
        self::assertSame(1, Certificate::count());
        self::assertSame($report->id, $case->currentCertificate->report_id);
        self::assertSame('held', $receipt->custodySession->fresh()->state);
        self::assertSame('applicant', $case->mainRun->primaryStep->waiting_party);
    }

    public function test_accepted_withdrawal_cancels_the_active_commission_and_preserves_custody_work(): void
    {
        $case = $this->inspected();
        $report = $this->draft($case, 'negative');
        $this->sign($case, $report);
        $minutes = $this->commission($case, 'positive', false);
        $receipt = $this->receiveWithDiscrepancy($case);
        $custody = $case->fresh()->mainRun->steps()->whereHas('definition', fn ($query) => $query->where('scope', 'custody_actual'))->firstOrFail();
        $withdrawals = app(WithdrawalService::class);
        $request = $withdrawals->request($case->id, $this->applicant->id, $case->fresh()->mainRun->lock_version,
            $this->key(), 'Applicant requests withdrawal before the commission signs.');
        $withdrawals->review($request->id, $this->manager->id, $case->fresh()->mainRun->lock_version, $this->key(), true,
            'Withdrawal accepted with independent obligations retained.', 'No unpaid service order remains.',
            'Custodian retains responsibility for return and discrepancy review.');
        self::assertSame('cancelled', $minutes->commission->fresh()->state);
        self::assertSame('draft', $minutes->fresh()->state);
        self::assertSame('signed', $report->fresh()->state);
        self::assertSame('closed', $case->fresh()->mainRun->lifecycle);
        self::assertSame('withdrawn', $case->fresh()->mainRun->closure_reason);
        self::assertSame('held', $receipt->custodySession->fresh()->state);
        self::assertContains($custody->fresh()->state, ['ready', 'waiting', 'in_progress']);
        self::assertSame('open', CustodyDiscrepancy::where('custody_session_id', $receipt->custody_session_id)->firstOrFail()->state);
        self::assertSame(1, Signature::count());
        self::assertSame(0, Certificate::count());
    }

    public function test_a_negative_second_opinion_cannot_bypass_commission_after_a_blocked_positive_result(): void
    {
        $case = $this->inspected();
        $this->receiveWithDiscrepancy($case);
        $positive = $this->draft($case);
        $this->sign($case, $positive);
        $this->review($case, 'reassign_technical', ['reason' => 'An independent opinion is needed before resolving the result',
            'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        $this->review($case, 'reuse_evidence', ['reason' => 'The performed physical inspection remains available']);
        $negative = $this->draft($case, 'negative');
        $this->travel(61)->seconds();
        $this->sign($case, $negative);

        self::assertSame('technical.result_review', $this->code($case));
        self::assertSame('signed', $positive->fresh()->state);
        self::assertSame('signed', $negative->fresh()->state);
        self::assertSame(2, Signature::count());
        self::assertSame(0, Certificate::count());
        $this->travel(49)->hours();
        try {
            $this->review($case, 'final_reject', ['reason' => 'Conflicting signed findings remain unresolved']);
            self::fail('A conflicting negative opinion requires commission resolution before final rejection.');
        } catch (DomainException) {
            self::assertSame('active', $case->fresh()->mainRun->lifecycle);
            self::assertSame('technical.result_review', $this->code($case));
        }
    }

    public function test_negative_opinions_with_different_authenticity_findings_require_commission_resolution(): void
    {
        $case = $this->inspected();
        $first = $this->draft($case, 'negative');
        $this->sign($case, $first);
        $this->review($case, 'reassign_technical', ['reason' => 'New provenance merits another independent finding',
            'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        $this->review($case, 'reuse_evidence', ['reason' => 'Reuse the performed physical review for this opinion']);
        $second = $this->draft($case, 'negative', ['authenticity_result' => 'undetermined',
            'public_note' => 'The available physical evidence cannot determine authenticity']);
        $this->travel(61)->seconds();
        $this->sign($case, $second);

        self::assertSame('technical.result_review', $this->code($case));
        self::assertSame('not_authentic', $first->fresh()->authenticity_result);
        self::assertSame('undetermined', $second->fresh()->authenticity_result);
        self::assertSame(2, Signature::count());
        self::assertSame(0, Certificate::count());
    }

    private function commission(CaseFile $case, string $conclusion, bool $sign = true): CommissionMinutes
    {
        $other = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        app(CaseService::class)->qualify($this->category->id, $other->id, $this->manager->id, true);
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $service = app(CommissionService::class);
        $source = ReportVersion::where('case_id', $case->id)->where('author_id', $this->manager->id)->where('state', 'signed')->latest('id')->firstOrFail();
        $commission = $service->create($case->id, $this->manager->id, $run->lock_version, $step->lock_version, $this->key(), [
            'reason' => 'Resolve the conflicting findings collectively', 'chair_id' => $this->manager->id,
            'members' => [['user_id' => $this->manager->id, 'source_report_id' => $source->id], ['user_id' => $other->id]],
        ]);
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $minutes = $service->saveMinutes($case->id, $commission->id, $this->manager->id, $run->lock_version, $step->lock_version, $this->key(), [
            'body' => 'The commission reviewed all physical evidence and prior reports; its collective reasoned conclusion is '.$conclusion,
            'conclusion' => $conclusion, 'authenticity_result' => $conclusion === 'positive' ? 'authentic' : 'not_authentic',
            'valuation_rial' => $conclusion === 'positive' ? 2500000 : null,
            'members' => [['user_id' => $this->manager->id, 'opinion' => $conclusion, 'note' => 'Reasoned collective finding'],
                ['user_id' => $other->id, 'opinion' => 'negative', 'note' => 'Recorded dissent does not mechanically override the explicit collective result']],
        ]);
        if ($sign) {
            $this->travel(61)->seconds();
            $case->refresh();
            $run = $case->mainRun;
            $step = $run->primaryStep;
            $challenge = $service->requestSignature($case->id, $commission->id, $minutes->id, $this->manager->id, 'review-session', $run->lock_version, $step->lock_version);
            $service->sign($case->id, $commission->id, $minutes->id, $this->manager->id, 'review-session', $challenge->id, $this->sms->code($challenge->id), $this->key());
        }

        return $minutes->refresh();
    }

    public function test_a_real_signed_positive_report_issues_one_certificate_and_exact_retry_is_idempotent(): void
    {
        $case = $this->inspected();
        $report = $this->draft($case);
        $challenge = $this->challenge($case, $report);
        $key = $this->key();
        $signature = $this->sign($case, $report, $challenge, $key);
        self::assertSame('result.choice', $this->code($case));
        self::assertSame('signed', $report->refresh()->state);
        self::assertSame('completed', $report->mission->state);
        self::assertSame(2000000, $case->fresh()->currentCertificate->valuation_rial);
        self::assertSame($report->id, $case->fresh()->currentCertificate->report_id);
        self::assertSame($signature->id, $this->sign($case, $report, $challenge, $key)->id);
        self::assertSame(1, Certificate::count());
        self::assertSame(1, Signature::count());
        self::assertSame([0], $this->sms->transportTransactions);
        Http::assertNothingSent();
    }

    public function test_signed_negative_result_opens_appeal_and_preserves_signed_history_on_reassignment(): void
    {
        $case = $this->inspected();
        $first = $this->draft($case, 'negative');
        $this->sign($case, $first);
        self::assertSame('technical.negative_decision', $this->code($case));
        self::assertSame('active', $case->fresh()->mainRun->lifecycle);
        self::assertSame(0, Certificate::count());
        $this->review($case, 'technical_appeal', ['reason' => 'New provenance documents are available'], true);
        self::assertSame('technical.appeal_review', $this->code($case));
        $this->review($case, 'reassign_technical', ['reason' => 'Previous physical evidence remains adequate for independent opinion',
            'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        self::assertSame('technical.documents_review', $this->code($case));
        self::assertSame(0, ActionRequest::where('case_id', $case->id)->where('state', 'open')->count());
        self::assertSame(2, ReviewMission::count());
        self::assertSame('signed', $first->refresh()->state);
        self::assertSame(1, ReportVersion::count());
        $this->review($case, 'reuse_evidence', ['reason' => 'Prior physical evidence and new provenance reviewed']);
        self::assertSame('report.draft', $this->code($case));
        $second = $this->draft($case, 'negative');
        self::assertNotSame($first->mission_id, $second->mission_id);
        self::assertSame(2, ReportVersion::count());
    }

    public function test_conflicting_signed_second_opinion_waits_for_resolution_without_issuing_certificate(): void
    {
        $case = $this->inspected();
        $first = $this->draft($case, 'negative');
        $this->sign($case, $first);
        $this->review($case, 'reassign_technical', ['reason' => 'Independent second opinion from existing inspection evidence', 'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        $this->review($case, 'reuse_evidence', ['reason' => 'Existing physical evidence is adequate']);
        $second = $this->draft($case, 'positive');
        $this->travel(61)->seconds();
        $this->sign($case, $second);
        self::assertSame('technical.result_review', $this->code($case));
        self::assertSame(0, Certificate::count());
        self::assertSame(2, Signature::count());
        self::assertSame('signed', $first->refresh()->state);
        self::assertSame('signed', $second->refresh()->state);
    }

    public function test_a_signature_code_cannot_attest_an_edited_draft_and_no_partial_result_is_committed(): void
    {
        $case = $this->inspected();
        $report = $this->draft($case);
        $challenge = $this->challenge($case, $report);
        $this->draft($case, extra: ['report_id' => $report->id, 'document_token' => app(ReportService::class)->documentToken($report), 'valuation_rial' => 3000000]);
        try {
            $this->sign($case, $report, $challenge);
            self::fail('A code for an older document cannot sign its edited content.');
        } catch (ValidationException) {
            self::assertSame('report.draft', $this->code($case));
            self::assertSame('draft', $report->refresh()->state);
            self::assertSame(0, Signature::count());
            self::assertSame(0, Certificate::count());
            self::assertNull($challenge->refresh()->used_at);
            self::assertSame(1, $challenge->attempts);
            self::assertSame(0, DB::transactionLevel());
        }
    }

    public function test_supervisor_final_rejection_waits_until_appeal_deadline_then_closes_only_main_work(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        try {
            $this->review($case, 'final_reject', ['reason' => 'Final review complete']);
            self::fail('Final rejection must preserve the announced appeal period.');
        } catch (DomainException) {
            self::assertSame('active', $case->fresh()->mainRun->lifecycle);
        }
        $this->travel(49)->hours();
        $case = $this->review($case, 'final_reject', ['reason' => 'No appeal received and final supervisory review complete']);
        self::assertSame('closed', $case->mainRun->lifecycle);
        self::assertSame('rejected', $case->mainRun->closure_reason);
        self::assertNull($case->mainRun->primary_step_instance_id);
        self::assertSame(1, Signature::count());
        self::assertSame(0, Certificate::count());
    }

    public function test_owner_cannot_finally_reject_and_cannot_finish_without_a_valid_certificate(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        try {
            $this->review($case, 'final_reject', ['reason' => 'Owner request'], true);
            self::fail('An applicant cannot perform supervisory final rejection.');
        } catch (AuthorizationException) {
            self::assertSame('active', $case->fresh()->mainRun->lifecycle);
        }
        $this->expectException(DomainException::class);
        $this->review($case, 'finish_appraisal', [], true);
    }

    public function test_owner_can_finish_a_certified_appraisal_without_moving_into_contract_work(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case));
        $certificate = $case->fresh()->current_certificate_id;
        $case = $this->review($case, 'finish_appraisal', [], true);
        self::assertSame('closed', $case->mainRun->lifecycle);
        self::assertSame('appraised_only', $case->mainRun->closure_reason);
        self::assertSame($certificate, $case->current_certificate_id);
        self::assertSame(0, DB::table('appraisal_contract_versions')->count());
    }

    public function test_current_technical_permissions_do_not_grant_supervisory_final_rejection(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        $this->travel(49)->hours();
        $role = Role::forceCreate(['name' => 'technical-without-final-rejection', 'title' => 'Technical reviewer']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.technical.review', 'appraisal.workflow.advance'])->pluck('id'));
        $this->manager->forceFill(['role_id' => $role->id])->save();
        $this->expectException(AuthorizationException::class);
        $this->review($case, 'final_reject', ['reason' => 'Technical reviewer cannot close this case']);
    }

    public function test_finish_revalidates_current_certificate_instead_of_trusting_the_result_step(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case));
        DB::table('appraisal_cases')->where('id', $case->id)->update(['current_certificate_id' => null]);
        try {
            $this->review($case, 'finish_appraisal', [], true);
            self::fail('Being in result.choice does not replace the required current certificate.');
        } catch (DomainException) {
            self::assertSame('active', $case->fresh()->mainRun->lifecycle);
            self::assertSame(1, Certificate::count());
            self::assertSame('result.choice', $this->code($case));
        }
    }

    public function test_three_review_rounds_preserve_the_actual_evidence_origin_and_each_signed_opinion(): void
    {
        $case = $this->inspected();
        $first = $this->draft($case, 'negative');
        $this->sign($case, $first);
        for ($round = 2; $round <= 3; $round++) {
            $this->review($case, 'reassign_technical', ['reason' => 'Independent review round '.$round.' uses the original adequate physical inspection',
                'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
            $this->review($case, 'reuse_evidence', ['reason' => 'Original physical evidence is adequate for review round '.$round]);
            $report = $this->draft($case, $round === 3 ? 'positive' : 'negative');
            $this->travel(61)->seconds();
            $this->sign($case, $report);
        }
        $third = ReviewMission::where('case_id', $case->id)->orderByDesc('sequence_no')->firstOrFail();
        self::assertSame(3, (int) $third->sequence_no);
        self::assertSame(2, (int) $third->sourceMission->sequence_no);
        self::assertSame((int) $first->mission_id, $third->sourceDecision->context['evidence_basis']['mission_id']);
        self::assertSame(3, ReportVersion::where('state', 'signed')->count());
        self::assertSame(3, Signature::count());
        self::assertSame(0, Certificate::count());
        self::assertSame('technical.result_review', $this->code($case));
    }

    public function test_signed_positive_commission_resolves_conflict_and_issues_a_minutes_based_certificate(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        $this->review($case, 'reassign_technical', ['reason' => 'Independent second opinion uses existing adequate physical evidence',
            'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        $this->review($case, 'reuse_evidence', ['reason' => 'Prior physical evidence is adequate']);
        $this->travel(61)->seconds();
        $this->sign($case, $this->draft($case));
        self::assertSame('technical.result_review', $this->code($case));
        $minutes = $this->commission($case, 'positive');
        self::assertSame('signed', $minutes->state);
        self::assertSame('completed', $minutes->commission->state);
        self::assertSame('result.choice', $this->code($case));
        $certificate = $case->fresh()->currentCertificate;
        self::assertSame($minutes->id, $certificate->minutes_id);
        self::assertNull($certificate->report_id);
        self::assertSame(2500000, $certificate->valuation_rial);
        self::assertSame(1, Certificate::count());
        self::assertSame(3, Signature::count());
    }

    public function test_completed_minutes_cannot_be_applied_as_the_result_of_a_new_active_commission(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        $previous = $this->commission($case, 'negative');
        $current = $this->commission($case, 'positive', false);
        $run = $case->fresh()->mainRun;
        $stepId = $run->primary_step_instance_id;
        $runVersion = $run->lock_version;
        $decisions = DB::table('appraisal_decisions')->orderBy('id')->get()->toJson();
        $signatureCount = Signature::count();

        try {
            DB::transaction(fn () => app(ResultService::class)->signedMinutes($previous, $this->manager->id, $this->key()));
            self::fail('Historical completed minutes cannot resolve the current commission mandate.');
        } catch (DomainException) {
            self::assertSame('commission.minutes', $this->code($case));
            self::assertSame('active', $current->commission->fresh()->state);
            self::assertSame('draft', $current->fresh()->state);
            self::assertSame('completed', $previous->commission->fresh()->state);
            self::assertSame('signed', $previous->fresh()->state);
            self::assertSame($stepId, $case->fresh()->mainRun->primary_step_instance_id);
            self::assertSame($runVersion, $case->fresh()->mainRun->lock_version);
            self::assertSame($decisions, DB::table('appraisal_decisions')->orderBy('id')->get()->toJson());
            self::assertSame($signatureCount, Signature::count());
            self::assertSame(0, Certificate::count());
        }
    }

    public function test_negative_commission_remains_authoritative_when_a_later_expert_gives_a_positive_opinion(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        $minutes = $this->commission($case, 'negative');
        self::assertSame('technical.negative_decision', $this->code($case));
        self::assertSame('active', $case->fresh()->mainRun->lifecycle);
        self::assertSame(0, Certificate::count());
        $this->review($case, 'reassign_technical', ['reason' => 'New provenance merits another expert review after commission',
            'assignee_id' => $this->manager->id, 'evidence_basis' => 'existing']);
        $this->review($case, 'reuse_evidence', ['reason' => 'Prior physical evidence remains adequate']);
        $this->travel(61)->seconds();
        $this->sign($case, $this->draft($case));
        self::assertSame('technical.result_review', $this->code($case));
        self::assertSame('signed', $minutes->refresh()->state);
        self::assertSame(0, Certificate::count());
        self::assertSame(3, Signature::count());
    }

    public function test_http_report_form_save_code_sign_and_certificate_keep_internal_evidence_private(): void
    {
        $case = $this->inspected();
        $this->actingAs($this->manager);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('appraisal::review.');
        $this->withCookie(config('session.cookie'), session()->getId());
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $this->post(route('appraisal.review.reports.save', $case->id), ['run_version' => $run->lock_version, 'step_version' => $step->lock_version,
            'form_token' => FormSchema::token(FormSchema::forForm($case->expertForm)), 'operation_key' => $this->key(), 'answers' => ['width' => 60], 'conclusion' => 'positive', 'authenticity_result' => 'authentic',
            'valuation_rial' => 2500000, 'public_note' => 'Public certified result', 'internal_note' => 'Private inspection evidence not for applicant'])
            ->assertRedirect(route('appraisal.intake.show', $case->id))->assertSessionHasNoErrors();
        $report = ReportVersion::where('case_id', $case->id)->firstOrFail();
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $this->post(route('appraisal.review.reports.code', ['case' => $case->id, 'report' => $report->id]),
            ['run_version' => $run->lock_version, 'step_version' => $step->lock_version])->assertRedirect()->assertSessionHasNoErrors();
        $challenge = SignatureChallenge::where('report_id', $report->id)->firstOrFail();
        $this->post(route('appraisal.review.reports.sign', ['case' => $case->id, 'report' => $report->id]), [
            'operation_key' => $this->key(), 'challenge_id' => $challenge->id, 'code' => $this->sms->code($challenge->id),
        ])->assertRedirect(route('appraisal.intake.show', $case->id))->assertSessionHasNoErrors();
        $certificate = $case->fresh()->currentCertificate;
        $this->actingAs($this->applicant);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Public certified result')->assertDontSee('Private inspection evidence not for applicant')->assertDontSee('appraisal::review.');
        $this->get(route('appraisal.review.certificate', ['case' => $case->id, 'certificate' => $certificate->id]))
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee($certificate->number)->assertSee('2,500,000')
            ->assertDontSee('Private inspection evidence not for applicant')->assertDontSee('content_digest')->assertDontSee('appraisal::review.');
        $other = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->actingAs($other)->get(route('appraisal.review.certificate', ['case' => $case->id, 'certificate' => $certificate->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_http_wrong_code_is_not_flashed_and_an_applicant_cannot_create_an_expert_report(): void
    {
        $case = $this->inspected();
        $this->actingAs($this->applicant);
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $this->post(route('appraisal.review.reports.save', $case->id), ['run_version' => $run->lock_version, 'step_version' => $step->lock_version,
            'form_token' => FormSchema::token(FormSchema::forForm($case->expertForm)), 'operation_key' => $this->key(), 'answers' => ['width' => 999], 'conclusion' => 'positive', 'authenticity_result' => 'authentic', 'valuation_rial' => 999999])->assertForbidden();
        self::assertSame(0, ReportVersion::count());
        $report = $this->draft($case);
        $this->actingAs($this->manager);
        $this->withCookie(config('session.cookie'), session()->getId());
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;
        $this->post(route('appraisal.review.reports.code', ['case' => $case->id, 'report' => $report->id]),
            ['run_version' => $run->lock_version, 'step_version' => $step->lock_version])->assertRedirect()->assertSessionHasNoErrors();
        $challenge = SignatureChallenge::where('report_id', $report->id)->firstOrFail();
        $wrongCode = $this->sms->code($challenge->id) === '000000' ? '111111' : '000000';
        $this->from(route('appraisal.intake.show', $case->id))->post(route('appraisal.review.reports.sign', ['case' => $case->id, 'report' => $report->id]), [
            'operation_key' => $this->key(), 'challenge_id' => $challenge->id, 'code' => $wrongCode,
        ])->assertRedirect(route('appraisal.intake.show', $case->id))->assertSessionHasErrors('code');
        self::assertNull(session()->getOldInput('code'));
        self::assertSame(1, $challenge->refresh()->attempts);
        self::assertSame(0, Signature::count());
        self::assertSame(0, Certificate::count());
    }

    public function test_http_peer_expert_sees_previous_finding_without_its_author_or_internal_note(): void
    {
        $case = $this->inspected();
        $report = $this->draft($case, 'negative', ['public_note' => 'Peer visible previous finding', 'internal_note' => 'Prior author internal evidence marker']);
        $this->sign($case, $report);
        $role = Role::forceCreate(['name' => 'private-technical-peer', 'title' => 'Technical peer']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.technical.review', 'appraisal.workflow.advance'])->pluck('id'));
        $peer = $this->makeUser($role->name, ['mobile_verified_at' => now(), 'name' => 'Current Expert']);
        app(CaseService::class)->qualify($this->category->id, $peer->id, $this->manager->id, true);
        $this->review($case, 'reassign_technical', ['reason' => 'Independent peer review', 'assignee_id' => $peer->id, 'evidence_basis' => 'existing']);
        $this->actingAs($peer)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Peer visible previous finding')
            ->assertDontSee('Prior author internal evidence marker')->assertDontSee('Private Original Expert Identity')->assertDontSee('appraisal::review.');
    }

    public function test_http_applicant_cannot_see_unsigned_report_or_commission_drafts_and_member_identities(): void
    {
        $case = $this->inspected();
        $report = $this->draft($case, 'negative', ['public_note' => 'Unsigned finding marker', 'internal_note' => 'Unsigned internal marker']);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()
            ->assertDontSee('Unsigned finding marker')->assertDontSee('Unsigned internal marker')->assertDontSee('Private Original Expert Identity');
        $this->sign($case, $report);
        $minutes = $this->commission($case, 'positive', false);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee($minutes->body)
            ->assertDontSee('Reasoned collective finding')->assertDontSee('Recorded dissent does not mechanically override the explicit collective result')
            ->assertDontSee('Private Original Expert Identity')->assertDontSee('appraisal::review.');
        self::assertSame('draft', $minutes->state);
    }

    public function test_http_cross_case_report_minutes_and_certificate_identifiers_are_not_found(): void
    {
        $negative = $this->inspected();
        $report = $this->draft($negative, 'negative');
        $this->sign($negative, $report);
        $minutes = $this->commission($negative, 'negative');
        $positive = $this->inspected();
        $this->sign($positive, $this->draft($positive));
        $certificate = $positive->fresh()->currentCertificate;
        $positive->refresh();
        $run = $positive->mainRun;
        $step = $run->primaryStep;
        $this->actingAs($this->manager)->post(route('appraisal.review.reports.code', ['case' => $positive->id, 'report' => $report->id]),
            ['run_version' => $run->lock_version, 'step_version' => $step->lock_version])->assertNotFound();
        $this->post(route('appraisal.review.minutes.code', ['case' => $positive->id, 'commission' => $minutes->commission_id, 'minutes' => $minutes->id]),
            ['run_version' => $run->lock_version, 'step_version' => $step->lock_version])->assertNotFound();
        $this->get(route('appraisal.review.certificate', ['case' => $negative->id, 'certificate' => $certificate->id]))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_http_non_chair_commission_member_can_read_collective_work_and_peer_identities(): void
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case, 'negative'));
        $minutes = $this->commission($case, 'positive', false);
        $member = User::findOrFail($minutes->commission->members()->where('user_id', '<>', $this->manager->id)->value('user_id'));
        $role = Role::forceCreate(['name' => 'read-commission-member', 'title' => 'Commission member']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.technical.review', 'appraisal.workflow.advance'])->pluck('id'));
        $member->forceFill(['role_id' => $role->id])->save();
        $this->actingAs($member)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Private Original Expert Identity')
            ->assertSee($minutes->body)->assertDontSee($this->applicant->mobile)->assertDontSee('appraisal::review.');
        self::assertNotSame((int) $member->id, (int) $case->fresh()->mainRun->primaryStep->assigned_to);
    }
}

/** Only this in-memory boundary retains the generated code; no real delivery runs. */
final class ReviewSmsBoundary
{
    private array $codes = [];

    public array $transportTransactions = [];

    public function record(string $channel, string $mobile, array $context): SmsLog
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('SMS transport must run outside business transactions.');
        }

        return SmsLog::create(['channel' => $channel, 'mobile' => $mobile, 'module' => 'appraisal', 'status' => 'queued'] + $context);
    }

    public function send(string $channel, string $mobile, array $values, array $context): void
    {
        $this->transportTransactions[] = DB::transactionLevel();
        $this->codes[$context['operation_key']] = $values['code'];
        DB::table('sms_logs')->where('operation_key', $context['operation_key'])->update(['status' => 'accepted']);
    }

    public function code(string $challengeId): string
    {
        return $this->codes['appraisal-signature:'.$challengeId];
    }
}
