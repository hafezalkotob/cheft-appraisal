<?php

namespace Cheft\Appraisal\Tests;

use App\Models\SmsLog;
use App\Models\Ticket;
use App\Sms\SmsManager;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Contracts\ContractRuntime;
use Cheft\Appraisal\Contracts\ContractService;
use Cheft\Appraisal\Contracts\ContractTickets;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Certificate;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Persistence\Schema\SignatureSchema;
use Cheft\Appraisal\Review\ResultService;
use Cheft\Appraisal\Review\SignatureChallenges;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\ExecutionContext;
use Cheft\Appraisal\Workflow\RuntimeRegistry;
use Cheft\Appraisal\Workflow\StepHandler;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Cheft\Appraisal\Workflow\WorkflowEngine;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class ContractServiceTest extends IsolatedDatabaseTestCase
{
    private ContractService $contracts;

    private ContractAuthorizer $authorizer;

    private object $sms;

    private object $result;

    private static int $serial = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('mobile')->nullable();
            $table->timestamp('mobile_verified_at')->nullable();
            $table->timestamp('restricted_at')->nullable();
        });
        Schema::table('sms_logs', fn (Blueprint $table) => $table->string('status')->nullable());
        DB::table('users')->where('id', 1)->update(['mobile' => '09120000001', 'mobile_verified_at' => self::TIME]);
        DB::table('users')->where('id', 2)->update(['mobile' => '09120000002', 'mobile_verified_at' => self::TIME]);
        DB::table('users')->insert([
            ['id' => 3, 'name' => 'Ravi representative', 'mobile' => '09120000003', 'mobile_verified_at' => self::TIME],
            ['id' => 4, 'name' => 'Other staff', 'mobile' => '09120000004', 'mobile_verified_at' => self::TIME],
        ]);
        SignatureSchema::install();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $now = CarbonImmutable::parse(self::TIME)->addMinutes(self::$serial * 10);
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        app('config')->set('hashing', ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 4]]);
        app()->instance('hash', new HashManager(app()));
        $this->authorizer = new ContractAuthorizer;
        $access = new CaseAccess($this->authorizer);
        app()->instance(CaseAccess::class, $access);
        $this->contracts = new ContractService($access);
        app()->instance(ContractService::class, $this->contracts);
        app()->instance(SignatureChallenges::class, new SignatureChallenges);
        // Certificate-source integrity and the production runtime have separate integration tests.
        $this->result = new class
        {
            public bool $blocked = false;

            public function blockedIssuance(CaseFile $case, WorkflowRun $run): bool
            {
                return $this->blocked;
            }

            public function conflicts(WorkflowRun $run): bool
            {
                return false;
            }

            public function assertCertificate(Certificate $certificate, CaseFile $case, WorkflowRun $run): void {}
        };
        app()->instance(ResultService::class, $this->result);
        app()->instance(ContractTickets::class, new class
        {
            public function prepareDraft(ContractVersion $contract, int $actorId): Ticket
            {
                if (! $contract->negotiation_ticket_id) {
                    $contract->forceFill(['negotiation_ticket_id' => DB::table('tickets')->insertGetId([])])->save();
                }

                return Ticket::findOrFail($contract->negotiation_ticket_id);
            }
        });
        $registry = new RuntimeRegistry;
        $registry->registerRuntime(ContractRuntime::CONTRACT)->registerHandler(ContractRuntime::CONTRACT, 'test.contract', 1, new class implements StepHandler
        {
            public function enter(ExecutionContext $context): void {}

            public function validate(ExecutionContext $context, string $action, array $input): void {}
        })->registerGuard(ContractRuntime::CONTRACT, 'test.close', fn (): bool => true)->registerEffect(ContractRuntime::CONTRACT, 'test.close', static function (): void {});
        app()->instance(WorkflowEngine::class, new WorkflowEngine($registry, $this->authorizer));
        $this->sms = new class
        {
            public string $code = '';

            public int $sent = 0;

            private ?SmsLog $log = null;

            public function record(string $purpose, string $mobile, array $context): SmsLog
            {
                return $this->log = SmsLog::findOrFail(DB::table('sms_logs')->insertGetId(['status' => 'accepted']));
            }

            public function send(string $purpose, string $mobile, array $variables, array $context): SmsLog
            {
                $this->code = $variables['code'];
                $this->sent++;

                return $this->log;
            }
        };
        app()->instance(SmsManager::class, $this->sms);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function graph(string $capacity = 'owner'): array
    {
        $serial = ++self::$serial;
        $workflow = $this->insert('appraisal_workflows', ['code' => 'contract-'.$serial, 'name' => 'Contract fixture']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published',
            'runtime_contract' => ContractRuntime::CONTRACT, 'policy_snapshot' => json_encode(['entry_step_code' => 'contract.draft', 'supervisor_id' => 1, 'contract_manager_id' => 1, 'applicant_commands' => true]), 'published_at' => self::TIME]);
        $definitions = [];
        foreach (['contract.draft', 'contract.customer_review', 'contract.ravi_signature'] as $code) {
            $definitions[$code] = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => $code,
                'phase_code' => 'contract', 'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'test.contract',
                'policy' => json_encode(['applicant_actions' => $code === 'contract.customer_review' ? ['applicant_signed'] : []])]);
        }
        foreach (array_slice(ContractRuntime::EDGES, 1) as [$from, $action, $to]) {
            $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $definitions[$from],
                'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $definitions[$to]]);
        }
        $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $definitions['contract.ravi_signature'],
            'action_key' => 'ravi_signed', 'target_kind' => 'end', 'guard_key' => 'test.close', 'effect_key' => 'test.close']);
        $artwork = $this->insert('appraisal_artworks', ['public_id' => 'contract-artwork-'.$serial, 'category_id' => 1, 'display_title' => 'Painting']);
        $form = $this->insert('appraisal_forms', ['scope' => 'applicant', 'code' => 'contract-form-'.$serial]);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['tracking' => 'CONTRACT-'.$serial, 'user_id' => 2, 'artwork_id' => $artwork, 'category_id' => 1,
            'applicant_form_id' => $formId, 'expert_form_id' => $formId, 'initial_workflow_version_id' => $version, 'supervisor_id' => 1]);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1,
            'title' => 'Painting', 'capacity' => $capacity, 'declared_price_known' => true, 'declared_value_rial' => 2000000,
            'state' => 'submitted', 'submitted_at' => self::TIME, 'prepared_at' => self::TIME]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'contract-run-'.$serial]);
        $step = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $definitions['contract.draft'], 'workflow_version_id' => $version,
            'assigned_to' => 1, 'followup_user_id' => 1, 'waiting_party' => 'staff', 'entered_at' => self::TIME, 'creation_key' => 'contract-step-'.$serial]);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId,
            'submission_id' => $submission, 'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Review', 'assigned_at' => self::TIME, 'state' => 'completed', 'ended_at' => self::TIME]);
        $report = $this->insert('appraisal_report_versions', ['mission_id' => $mission, 'case_id' => $case, 'run_id' => $run, 'form_id' => $formId,
            'author_id' => 1, 'version_no' => 1, 'state' => 'signed', 'signed_at' => self::TIME,
            'conclusion' => 'positive', 'authenticity_result' => 'authentic', 'valuation_rial' => 2000000, 'content_digest' => str_repeat('a', 64)]);
        $certificate = Certificate::create(['case_id' => $case, 'artwork_id' => $artwork, 'version_no' => 1, 'number' => 'CERT-'.$serial,
            'report_id' => $report, 'result_snapshot' => ['source_digest' => str_repeat('a', 64)], 'valuation_rial' => 2000000, 'issued_at' => self::TIME, 'issuance_key' => 'contract-cert-'.$serial]);
        $request = $this->insert('appraisal_service_requests', ['origin_case_id' => $case, 'artwork_id' => $artwork, 'certificate_id' => $certificate->id,
            'type' => 'auction', 'requested_by' => 2, 'followup_user_id' => 1, 'state' => 'contracting', 'request_key' => 'contract-request-'.$serial]);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run, 'current_submission_id' => $submission, 'current_certificate_id' => $certificate->id]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $step]);

        return compact('case', 'run', 'step', 'certificate', 'request', 'submission');
    }

    private function versions(array $g): array
    {
        $run = WorkflowRun::findOrFail($g['run']);

        return [$run->lock_version, $run->primaryStep->lock_version];
    }

    private function save(array $g, array $input = [], ?string $key = null, int $actor = 1): ContractVersion
    {
        [$run, $step] = $this->versions($g);

        return $this->contracts->saveDraft($g['case'], $actor, $run, $step, $key ?? 'contract-save-'.$g['case'].'-'.$run,
            $input + ['body' => 'Manually supplied contract text.', 'terms' => ['reserve_price_rial' => '2000000', 'commission_percent' => '12.5']]);
    }

    private function verify(array $g, ContractVersion $contract, string $capacity = 'owner', array $input = [], int $actor = 1): ContractVersion
    {
        [$run, $step] = $this->versions($g);

        return $this->contracts->verifyCapacity($g['case'], $contract->id, $actor, $run, $step, 'contract-verify-'.$g['case'].'-'.$run,
            $input + ['capacity' => $capacity, 'evidence_reference' => 'Document archive reference 17', 'note' => 'Documentary authority reviewed',
                'principal_name' => $capacity === 'representative' ? 'Documented principal' : null]);
    }

    private function offer(array $g, ?ContractVersion $contract = null, int $ravi = 3): ContractVersion
    {
        $contract ??= $this->verify($g, $this->save($g));
        [$run, $step] = $this->versions($g);

        return $this->contracts->offer($g['case'], $contract->id, 1, $run, $step, 'contract-offer-'.$g['case'].'-'.$run, $ravi);
    }

    private function challenge(array $g, ContractVersion $contract, int $actor = 2): SignatureChallenge
    {
        [$run, $step] = $this->versions($g);

        return $this->contracts->requestSignature($g['case'], $contract->id, $actor, 'contract-session-'.$actor, $run, $step);
    }

    private function sign(array $g, ContractVersion $contract, int $actor = 2): Signature
    {
        $challenge = $this->challenge($g, $contract, $actor);

        return $this->contracts->sign($g['case'], $contract->id, $actor, 'contract-session-'.$actor, $challenge->id, $this->sms->code,
            'contract-sign-'.$contract->id.'-'.$actor);
    }

    public function test_partial_draft_is_versioned_encrypted_and_replay_does_not_duplicate_or_bump(): void
    {
        $g = $this->graph();
        $contract = $this->save($g, ['body' => ''], 'draft-repeat');
        self::assertSame(1, $contract->version_no);
        self::assertSame('draft', $contract->state);
        self::assertSame(2000000, $contract->terms_snapshot['commercial']['reserve_price_rial']);
        self::assertStringNotContainsString('commission_percent', DB::table('appraisal_contract_versions')->where('id', $contract->id)->value('terms_snapshot'));
        self::assertSame($contract->id, $this->save($g, ['body' => ''], 'draft-repeat')->id);
        self::assertSame(1, WorkflowRun::findOrFail($g['run'])->lock_version);
        $contract = $this->verify($g, $contract);
        $this->expectException(ValidationException::class);
        $this->offer($g, $contract);
    }

    public function test_current_document_token_is_required_and_every_save_clears_capacity_evidence(): void
    {
        $g = $this->graph();
        $contract = $this->verify($g, $this->save($g));
        $token = $this->contracts->documentToken($contract);
        $updated = $this->save($g, ['contract_id' => $contract->id, 'document_token' => $token, 'body' => 'Updated contract text']);
        self::assertArrayNotHasKey('capacity_verification', $updated->terms_snapshot);
        try {
            $this->save($g, ['contract_id' => $contract->id, 'document_token' => $token, 'body' => 'Stale content']);
            self::fail('A stale document token must not overwrite current work.');
        } catch (ValidationException) {
            self::assertSame('Updated contract text', $contract->refresh()->body);
        }
        $this->expectException(DomainException::class);
        $this->offer($g, $updated);
    }

    public function test_declared_capacity_is_not_itself_verification_and_only_authorized_staff_can_record_proof(): void
    {
        $g = $this->graph('representative');
        $contract = $this->save($g);
        try {
            $this->offer($g, $contract);
            self::fail('Self-declared representation does not prove authority.');
        } catch (DomainException) {
            self::assertSame('draft', $contract->refresh()->state);
        }
        try {
            $this->verify($g, $contract, 'representative', [], 2);
            self::fail('An applicant cannot verify their own representation.');
        } catch (AuthorizationException) {
            self::assertArrayNotHasKey('capacity_verification', $contract->refresh()->terms_snapshot);
        }
        $this->authorizer->denied[] = '4:appraisal.contracts.capacity.verify';
        try {
            $this->verify($g, $contract, 'representative', [], 4);
            self::fail('Permission must be current.');
        } catch (AuthorizationException) {
            self::assertSame('draft', $contract->refresh()->state);
        }
        $this->expectException(ValidationException::class);
        $this->verify($g, $contract, 'representative', ['principal_name' => ' ']);
    }

    public function test_offer_freezes_exact_applicant_representative_certificate_and_ticket_before_digest(): void
    {
        $g = $this->graph('representative');
        $contract = $this->offer($g, $this->verify($g, $this->save($g), 'representative'));
        $terms = $contract->terms_snapshot;
        self::assertSame('offered', $contract->state);
        self::assertSame(2, $terms['applicant']['id']);
        self::assertSame('representative', $terms['applicant']['capacity']);
        self::assertSame('Documented principal', $terms['applicant']['principal_name']);
        self::assertSame(3, $terms['ravi_signer']['id']);
        self::assertSame($g['certificate']->id, $terms['certificate']['id']);
        self::assertNotNull($contract->negotiation_ticket_id);
        self::assertSame($contract->content_digest, $this->contracts->documentToken($contract));
        self::assertSame('contract.customer_review', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
        self::assertSame(2, (int) WorkflowRun::findOrFail($g['run'])->primaryStep->assigned_to);
        $this->expectException(LogicException::class);
        $contract->forceFill(['body' => 'Changed after offer'])->save();
    }

    public function test_two_exact_signatures_close_only_the_main_appraisal_and_closed_replay_is_idempotent(): void
    {
        $g = $this->graph();
        $contract = $this->offer($g);
        $digest = $this->contracts->documentToken($contract);
        DB::commit();
        $applicant = $this->sign($g, $contract);
        self::assertSame('signed', $contract->refresh()->state);
        self::assertSame('contract.ravi_signature', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
        self::assertSame(3, (int) WorkflowRun::findOrFail($g['run'])->primaryStep->assigned_to);
        $ravi = $this->sign($g, $contract, 3);
        $run = WorkflowRun::findOrFail($g['run']);
        self::assertSame('closed', $run->lifecycle);
        self::assertSame('contract_completed', $run->closure_reason);
        self::assertNull($run->primary_step_instance_id);
        self::assertSame('completed', $contract->refresh()->state);
        self::assertSame('contract_completed', $contract->serviceRequest->state);
        self::assertNull($contract->serviceRequest->fulfillment_run_id);
        self::assertSame(1, WorkflowRun::where('case_id', $g['case'])->count());
        self::assertSame($digest, $this->contracts->documentToken($contract));
        self::assertSame($applicant->content_digest, $ravi->content_digest);
        foreach ([$applicant, $ravi] as $signature) {
            self::assertSame($signature->id, $this->contracts->sign($g['case'], $contract->id, $signature->user_id,
                'contract-session-'.$signature->user_id, $signature->challenge_id, '000000', 'contract-sign-'.$contract->id.'-'.$signature->user_id)->id);
        }
        self::assertSame(2, $contract->signatures()->count());
        self::assertSame(2, $this->sms->sent);
        self::assertSame(1, Certificate::where('case_id', $g['case'])->count());
    }

    public function test_reasoned_revision_supersedes_unused_challenges_and_preserves_old_signed_content(): void
    {
        $g = $this->graph();
        $old = $this->offer($g);
        DB::commit();
        $signature = $this->sign($g, $old);
        $pending = $this->challenge($g, $old, 3);
        $digest = $this->contracts->documentToken($old);
        [$run, $step] = $this->versions($g);
        $new = $this->contracts->revise($g['case'], $old->id, 1, $run, $step, 'contract-revise-'.$old->id, 'Applicant requested a commercial amendment');
        self::assertSame(2, $new->version_no);
        self::assertSame($old->id, (int) $new->previous_version_id);
        self::assertSame('draft', $new->state);
        self::assertSame('superseded', $old->refresh()->state);
        self::assertSame($old->body, $new->body);
        self::assertSame($digest, $this->contracts->documentToken($old));
        self::assertSame($digest, $signature->refresh()->content_digest);
        self::assertNotNull($pending->refresh()->superseded_at);
        self::assertNull($signature->challenge->superseded_at);
        self::assertArrayNotHasKey('capacity_verification', $new->terms_snapshot);
        self::assertArrayNotHasKey('ravi_signer', $new->terms_snapshot);
        self::assertSame('contract.draft', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
        self::assertSame(1, (int) WorkflowRun::findOrFail($g['run'])->primaryStep->assigned_to);
        $this->expectException(DomainException::class);
        $this->contracts->sign($g['case'], $old->id, 3, 'contract-session-3', $pending->id, $this->sms->code, 'superseded-sign-'.$old->id);
    }

    public function test_ravi_cannot_sign_before_applicant_and_another_authorized_user_cannot_replace_the_offered_signer(): void
    {
        $g = $this->graph();
        $contract = $this->offer($g);
        DB::commit();
        try {
            $this->challenge($g, $contract, 3);
            self::fail('Ravi may not sign first.');
        } catch (DomainException) {
            self::assertSame(0, $contract->signatures()->count());
        }
        $this->sign($g, $contract);
        $this->expectException(AuthorizationException::class);
        $this->challenge($g, $contract, 4);
    }

    public function test_hold_or_unresolved_result_blocks_signing_and_revoked_certificate_blocks_preparation(): void
    {
        $g = $this->graph();
        $contract = $this->offer($g);
        $run = WorkflowRun::findOrFail($g['run']);
        $hold = $this->insert('appraisal_holds', ['run_id' => $run->id, 'created_by' => 1, 'kind' => 'information', 'scope' => 'main_service',
            'reason' => 'Outstanding documents', 'opened_at' => self::TIME]);
        DB::commit();
        try {
            $this->challenge($g, $contract);
            self::fail('An active hold blocks signing.');
        } catch (DomainException) {
            self::assertSame(0, $this->sms->sent);
        }
        DB::table('appraisal_holds')->where('id', $hold)->update(['released_at' => self::TIME]);
        $this->result->blocked = true;
        try {
            $this->challenge($g, $contract);
            self::fail('Unresolved domain work blocks signing.');
        } catch (DomainException) {
            self::assertSame(0, $this->sms->sent);
        }
        $this->result->blocked = false;
        $g['certificate']->forceFill(['status' => 'revoked'])->save();
        $this->expectException(DomainException::class);
        $this->challenge($g, $contract);
    }

    public function test_stale_versions_unknown_fields_and_wrong_current_document_cannot_change_a_draft(): void
    {
        $g = $this->graph();
        $contract = $this->save($g);
        try {
            $this->contracts->saveDraft($g['case'], 1, 0, 0, 'stale-contract-'.$g['case'], ['body' => 'Stale write']);
            self::fail('Stale workflow versions must be rejected.');
        } catch (ValidationException) {
            self::assertSame('Manually supplied contract text.', $contract->refresh()->body);
        }
        try {
            $this->save($g, ['terms' => ['capacity_verification' => ['verified_by' => 1]]]);
            self::fail('A client cannot inject documentary verification.');
        } catch (ValidationException) {
            self::assertArrayNotHasKey('capacity_verification', $contract->refresh()->terms_snapshot);
        }
        $this->expectException(DomainException::class);
        $this->save($g, ['contract_id' => $contract->id + 1, 'document_token' => $this->contracts->documentToken($contract)]);
    }

    public function test_revoked_verifier_or_signer_role_and_changed_declaration_prevent_signature(): void
    {
        $g = $this->graph();
        $contract = $this->offer($g);
        DB::commit();
        $this->authorizer->denied[] = '1:appraisal.contracts.capacity.verify';
        try {
            $this->challenge($g, $contract);
            self::fail('Capacity verification must retain current staff authority.');
        } catch (DomainException) {
            self::assertSame(0, $this->sms->sent);
        }
        $this->authorizer->denied = [];
        DB::table('appraisal_applicant_submissions')->where('id', $g['submission'])->update(['capacity' => 'representative']);
        try {
            $this->challenge($g, $contract);
            self::fail('A changed declaration cannot silently change the offered capacity.');
        } catch (DomainException) {
            self::assertSame(0, $this->sms->sent);
        }
        DB::table('appraisal_applicant_submissions')->where('id', $g['submission'])->update(['capacity' => 'owner']);
        $this->sign($g, $contract);
        $this->authorizer->denied[] = '3:appraisal.contracts.sign';
        $this->expectException(AuthorizationException::class);
        $this->challenge($g, $contract, 3);
    }

    public function test_offer_rejects_applicant_as_ravi_and_a_restricted_or_unverified_applicant(): void
    {
        $g = $this->graph();
        $contract = $this->verify($g, $this->save($g));
        try {
            $this->offer($g, $contract, 2);
            self::fail('One account cannot sign for both parties.');
        } catch (AuthorizationException) {
            self::assertSame('draft', $contract->refresh()->state);
        }
        DB::table('users')->where('id', 2)->update(['mobile_verified_at' => null]);
        $this->expectException(AuthorizationException::class);
        $this->offer($g, $contract);
    }

    public function test_offer_replay_rechecks_current_permission_and_changed_payload_cannot_reuse_key(): void
    {
        $g = $this->graph();
        $contract = $this->verify($g, $this->save($g));
        [$run, $step] = $this->versions($g);
        $key = 'offer-replay-'.$g['case'];
        $this->contracts->offer($g['case'], $contract->id, 1, $run, $step, $key, 3);
        self::assertSame($contract->id, $this->contracts->offer($g['case'], $contract->id, 1, $run, $step, $key, 3)->id);
        try {
            $this->contracts->offer($g['case'], $contract->id, 1, $run, $step, $key, 4);
            self::fail('A different signer is a different operation.');
        } catch (DomainException) {
            self::assertSame(3, $contract->refresh()->terms_snapshot['ravi_signer']['id']);
        }
        $this->authorizer->denied[] = '1:appraisal.contracts.offer';
        $this->expectException(AuthorizationException::class);
        $this->contracts->offer($g['case'], $contract->id, 1, $run, $step, $key, 3);
    }

    public function test_contract_permission_does_not_replace_the_configured_responsibility(): void
    {
        $g = $this->graph();
        $this->authorizer->denied[] = '4:appraisal.cases.supervise';
        [$run, $step] = $this->versions($g);
        $this->expectException(AuthorizationException::class);
        $this->contracts->saveDraft($g['case'], 4, $run, $step, 'unassigned-contract-draft', ['body' => 'Unauthorized draft']);
    }
}

final class ContractAuthorizer implements WorkflowAuthorizer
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
