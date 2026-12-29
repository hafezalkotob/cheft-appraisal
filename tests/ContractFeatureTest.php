<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Tickets;
use App\Sms\SmsManager;
use Cheft\Appraisal\Contracts\ContractDefinitionFactory;
use Cheft\Appraisal\Contracts\ContractService;
use Cheft\Appraisal\Contracts\ServiceRequests;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\ServiceRequest;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Operations\VisitService;
use Cheft\Appraisal\Operations\WithdrawalService;
use Cheft\Appraisal\Review\ReportService;
use Cheft\Appraisal\Review\ReviewService;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use DomainException;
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
final class ContractFeatureTest extends TestCase
{
    use InteractsWithAccess;

    private User $manager;

    private User $applicant;

    private CategoryRecord $category;

    private ContractFeatureSmsBoundary $sms;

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
        $this->sms = new ContractFeatureSmsBoundary;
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
        $version = app(ContractDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test-1'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Onsite', 'version' => 'test-1'], $this->manager->id, $this->manager->id);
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

    private function inspected(): CaseFile
    {
        $case = $this->technical();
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

    private function certified(): CaseFile
    {
        $case = $this->inspected();
        $this->sign($case, $this->draft($case));

        return $case->refresh();
    }

    private function service(CaseFile $case, string $type): ServiceRequest
    {
        $run = $case->refresh()->mainRun;

        return app(ServiceRequests::class)->request($case->id, $this->applicant->id, $type, $run->lock_version, $run->primaryStep->lock_version, $this->key());
    }

    private function offered(CaseFile $case, ?ContractVersion $draft = null): ContractVersion
    {
        $service = app(ContractService::class);
        if (! $draft) {
            $this->service($case, 'auction');
            $run = $case->refresh()->mainRun;
            $draft = $service->saveDraft($case->id, $this->manager->id, $run->lock_version, $run->primaryStep->lock_version, $this->key(),
                ['body' => "Complete test agreement\nA second paragraph for review.", 'terms' => ['commission_percent' => 5]]);
        }
        $run = $case->refresh()->mainRun;
        $draft = $service->verifyCapacity($case->id, $draft->id, $this->manager->id, $run->lock_version, $run->primaryStep->lock_version, $this->key(),
            ['capacity' => 'owner', 'evidence_reference' => 'Private proof document reference', 'note' => 'Private proof review note']);
        $run = $case->refresh()->mainRun;

        return $service->offer($case->id, $draft->id, $this->manager->id, $run->lock_version, $run->primaryStep->lock_version, $this->key(), $this->manager->id);
    }

    private function contractSign(CaseFile $case, ContractVersion $contract, User $actor): Signature
    {
        $this->travel(61)->seconds();
        $run = $case->refresh()->mainRun;
        $service = app(ContractService::class);
        $challenge = $service->requestSignature($case->id, $contract->id, $actor->id, 'contract-session-'.$actor->id, $run->lock_version, $run->primaryStep->lock_version);

        return $service->sign($case->id, $contract->id, $actor->id, 'contract-session-'.$actor->id, $challenge->id, $this->sms->code($challenge->id), $this->key());
    }

    public function test_both_parties_complete_one_version_and_official_followup_survives(): void
    {
        $case = $this->certified();
        $official = $this->service($case, 'official');
        $primary = $case->refresh()->mainRun->primary_step_instance_id;
        self::assertSame($official->id, $this->service($case, 'official')->id);
        self::assertSame($primary, $case->refresh()->mainRun->primary_step_instance_id);
        $contract = $this->offered($case);
        self::assertNotNull($contract->negotiation_ticket_id);
        $applicant = $this->contractSign($case, $contract, $this->applicant);
        self::assertSame('contract.ravi_signature', $case->refresh()->mainRun->primaryStep->definition->code);
        $ravi = $this->contractSign($case, $contract, $this->manager);
        self::assertSame($applicant->content_digest, $ravi->content_digest);
        self::assertSame('completed', $contract->refresh()->state);
        self::assertSame('closed', $case->refresh()->mainRun->lifecycle);
        self::assertSame('contract_completed', $case->mainRun->closure_reason);
        self::assertSame('contract_completed', $contract->serviceRequest->state);
        self::assertNull($contract->serviceRequest->fulfillment_run_id);
        self::assertSame('active', $official->fresh()->fulfillmentRun->lifecycle);
        self::assertSame('ready', $official->fresh()->fulfillmentRun->primaryStep->state);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Complete test agreement')->assertDontSee('Private proof document reference')->assertDontSee('Private proof review note')->assertDontSee('appraisal::contracts.');
        Http::assertNothingSent();
    }

    public function test_revision_preserves_history_and_invalidates_the_old_unsigned_challenge(): void
    {
        $case = $this->certified();
        $old = $this->offered($case);
        $run = $case->refresh()->mainRun;
        $service = app(ContractService::class);
        $challenge = $service->requestSignature($case->id, $old->id, $this->applicant->id, 'old-session', $run->lock_version, $run->primaryStep->lock_version);
        $run = $case->refresh()->mainRun;
        $draft = $service->revise($case->id, $old->id, $this->manager->id, $run->lock_version, $run->primaryStep->lock_version, $this->key(), 'Negotiated amendment');
        self::assertSame('superseded', $old->fresh()->state);
        self::assertNotNull($challenge->fresh()->superseded_at);
        self::assertSame($old->id, $draft->previous_version_id);
        self::assertNull($draft->terms_snapshot['capacity_verification'] ?? null);
        try {
            $service->sign($case->id, $old->id, $this->applicant->id, 'old-session', $challenge->id, $this->sms->code($challenge->id), $this->key());
            self::fail('A superseded document must not be signed.');
        } catch (DomainException|ValidationException $exception) {
            self::assertSame(0, $old->signatures()->count());
        }
        $new = $this->offered($case, $draft);
        self::assertNotSame($old->negotiation_ticket_id, $new->negotiation_ticket_id);
        $this->contractSign($case, $new, $this->applicant);
        $this->contractSign($case, $new, $this->manager);
        self::assertSame(2, $new->signatures()->count());
        self::assertSame(0, $old->signatures()->count());
    }

    public function test_negotiation_reply_and_resolution_do_not_advance_or_sign(): void
    {
        $case = $this->certified();
        $contract = $this->offered($case);
        $ticket = $contract->negotiationTicket;
        $primary = $case->refresh()->mainRun->primary_step_instance_id;
        app(Tickets::class)->reply($this->applicant, $ticket, 'Please change a condition.');
        app(Tickets::class)->resolve($this->manager, $ticket->refresh());
        self::assertSame($primary, $case->refresh()->mainRun->primary_step_instance_id);
        self::assertSame('offered', $contract->fresh()->state);
        self::assertSame(0, $contract->signatures()->count());
        self::assertSame('resolved', $ticket->refresh()->status);
    }

    public function test_http_draft_is_private_and_wrong_case_contract_is_not_found(): void
    {
        $case = $this->certified();
        $this->service($case, 'auction');
        $run = $case->refresh()->mainRun;
        $this->actingAs($this->manager)->post(route('appraisal.contracts.save', $case->id), ['run_version' => $run->lock_version, 'step_version' => $run->primaryStep->lock_version,
            'operation_key' => $this->key(), 'body' => 'Private unsigned contract draft'])->assertRedirect()->assertSessionHasNoErrors();
        $contract = ContractVersion::where('case_id', $case->id)->firstOrFail();
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Private unsigned contract draft')->assertDontSee('appraisal::contracts.');
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('Private unsigned contract draft');
        $other = $this->certified();
        $run = $other->refresh()->mainRun;
        $this->actingAs($this->manager)->post(route('appraisal.contracts.code', ['case' => $other->id, 'contract' => $contract->id]),
            ['run_version' => $run->lock_version, 'step_version' => $run->primaryStep->lock_version])->assertNotFound();
    }

    public function test_http_bad_signature_code_is_not_flashed_and_unrelated_technical_expert_cannot_read_contract(): void
    {
        $case = $this->certified();
        $contract = $this->offered($case);
        $role = Role::forceCreate(['name' => 'contract-unrelated-technical', 'title' => 'Technical only']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.technical.review', 'appraisal.workflow.advance'])->pluck('id'));
        $this->manager->forceFill(['role_id' => $role->id])->save();
        $this->actingAs($this->manager)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('Complete test agreement');
        $this->manager->forceFill(['role_id' => Role::where('name', Role::SUPER_ADMIN)->value('id')])->save();
        $this->actingAs($this->applicant);
        $this->withCookie(config('session.cookie'), session()->getId());
        $run = $case->refresh()->mainRun;
        $this->post(route('appraisal.contracts.code', ['case' => $case->id, 'contract' => $contract->id]),
            ['run_version' => $run->lock_version, 'step_version' => $run->primaryStep->lock_version])->assertRedirect()->assertSessionHasNoErrors();
        $challenge = SignatureChallenge::where('contract_id', $contract->id)->firstOrFail();
        $wrong = $this->sms->code($challenge->id) === '000000' ? '111111' : '000000';
        $this->from(route('appraisal.intake.show', $case->id))->post(route('appraisal.contracts.sign', ['case' => $case->id, 'contract' => $contract->id]),
            ['operation_key' => $this->key(), 'challenge_id' => $challenge->id, 'code' => $wrong])->assertRedirect()->assertSessionHasErrors('code');
        self::assertNull(session()->getOldInput('code'));
        self::assertSame(1, $challenge->refresh()->attempts);
        self::assertSame(0, $contract->signatures()->count());
    }

    public function test_owner_can_finish_without_contract_and_official_followup_remains_open(): void
    {
        $case = $this->certified();
        $official = $this->service($case, 'official');
        $this->review($case, 'finish_appraisal', [], true);
        self::assertSame('appraised_only', $case->refresh()->mainRun->closure_reason);
        self::assertSame('active', $official->fresh()->fulfillmentRun->lifecycle);
        self::assertSame(0, ContractVersion::count());
    }

    public function test_withdrawal_cancels_the_incomplete_contract_but_keeps_signatures_and_official_work(): void
    {
        $case = $this->certified();
        $official = $this->service($case, 'official');
        $contract = $this->offered($case);
        $signature = $this->contractSign($case, $contract, $this->applicant);
        $run = $case->refresh()->mainRun;
        $withdrawals = app(WithdrawalService::class);
        $withdrawal = $withdrawals->request($case->id, $this->applicant->id, $run->lock_version, $this->key(), 'Withdraw auction cooperation');
        $run = $case->refresh()->mainRun;
        $withdrawals->review($withdrawal->id, $this->manager->id, $run->lock_version, $this->key(), true, 'Withdrawal approved', 'No open payment requires refund', 'No artwork is held by the organization');
        self::assertSame('cancelled', $contract->fresh()->state);
        self::assertSame('cancelled', $contract->serviceRequest->state);
        self::assertSame($signature->id, $contract->signatures()->sole()->id);
        self::assertSame('active', $official->fresh()->fulfillmentRun->lifecycle);
    }

    public function test_a_certificate_with_a_changed_source_snapshot_cannot_request_services(): void
    {
        $case = $this->certified();
        $certificate = $case->currentCertificate;
        $snapshot = $certificate->result_snapshot;
        $snapshot['source_digest'] = str_repeat('0', 64);
        $certificate->forceFill(['result_snapshot' => $snapshot]);
        DB::table('appraisal_certificates')->where('id', $certificate->id)->update(['result_snapshot' => $certificate->getAttributes()['result_snapshot']]);
        try {
            $this->service($case, 'auction');
            self::fail('A linked certificate must match its actual signed result.');
        } catch (DomainException) {
            self::assertSame(0, ServiceRequest::count());
            self::assertSame('result.choice', $case->refresh()->mainRun->primaryStep->definition->code);
        }
    }
}

/** Only this in-memory boundary retains the generated code; no real delivery runs. */
final class ContractFeatureSmsBoundary
{
    private array $codes = [];

    public array $transportTransactions = [];

    public function record(string $channel, string $mobile, array $context): SmsLog
    {
        if (in_array($channel, ['appraisal_signature', 'appraisal_contract_signature'], true) && DB::transactionLevel() !== 0) {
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
