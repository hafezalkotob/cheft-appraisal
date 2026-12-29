<?php

namespace Cheft\Appraisal\Tests;

use App\Models\SmsLog;
use App\Sms\SmsDeliveryException;
use App\Sms\SmsManager;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use Cheft\Appraisal\Persistence\Schema\SignatureSchema;
use Cheft\Appraisal\Review\SignatureChallenges;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

/** No host bootstrap, external HTTP, real SMS or persistent database. */
final class SignatureChallengesTest extends IsolatedDatabaseTestCase
{
    private SignatureChallenges $signing;

    private SignatureSmsBoundary $sms;

    private string $digest;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Signature fixtures require isolated in-memory SQLite.');
        }
        SignatureSchema::install();
        Schema::table('users', function (Blueprint $table): void {
            $table->string('mobile')->nullable();
            $table->timestamp('mobile_verified_at')->nullable();
            $table->timestamp('restricted_at')->nullable();
        });
        Schema::table('sms_logs', function (Blueprint $table): void {
            $table->string('channel');
            $table->string('mobile');
            $table->string('status');
            $table->string('operation_key')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('reference')->nullable();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        // The API intentionally rejects ambient transactions. Fixtures stay only
        // in this class's guarded :memory: connection and are cleared per test.
        DB::table('appraisal_signatures')->delete();
        DB::table('appraisal_signature_challenges')->delete();
        DB::table('sms_logs')->delete();
        DB::table('users')->update(['mobile' => '+989120000000', 'mobile_verified_at' => self::TIME, 'restricted_at' => null, 'deleted_at' => null]);
        Container::getInstance()->instance('hash', new BcryptHasher(['rounds' => 4]));
        Hash::clearResolvedInstance('hash');
        $this->sms = new SignatureSmsBoundary;
        Container::getInstance()->instance(SmsManager::class, $this->sms);
        $this->signing = new SignatureChallenges;
        $this->digest = hash('sha256', 'Original document');
        Carbon::setTestNow(self::TIME);
        CarbonImmutable::setTestNow(self::TIME);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    private function graph(int $actorId = 1): array
    {
        $suffix = (string) Str::uuid();
        $workflow = $this->insert('appraisal_workflows', ['code' => 'sign-'.$suffix, 'name' => 'Signing']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.review.v1', 'published_at' => self::TIME]);
        $definition = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'report.signature', 'phase_code' => 'review', 'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'ravi.report']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'sign-'.$suffix]);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'SIGN-'.$suffix, 'category_id' => 1]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'sign:'.$suffix]);
        $step = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $definition, 'workflow_version_id' => $version, 'assigned_to' => $actorId, 'followup_user_id' => 1, 'waiting_party' => 'expert', 'entered_at' => self::TIME, 'creation_key' => 'sign:step:'.$suffix]);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId, 'expert_id' => $actorId, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Review', 'assigned_at' => self::TIME]);
        $report = $this->insert('appraisal_report_versions', ['mission_id' => $mission, 'case_id' => $case, 'run_id' => $run, 'form_id' => $formId, 'author_id' => $actorId, 'version_no' => 1]);
        $decision = $this->insert('appraisal_decisions', ['case_id' => $case, 'run_id' => $run, 'step_instance_id' => $step, 'actor_id' => 1, 'type' => 'commission', 'reason' => 'Review', 'operation_key' => 'decision:'.$suffix, 'decided_at' => self::TIME]);
        $commission = $this->insert('appraisal_commissions', ['case_id' => $case, 'run_id' => $run, 'sequence_no' => 1, 'created_by' => 1, 'chair_id' => $actorId, 'reason' => 'Review', 'source_decision_id' => $decision]);
        $minutes = $this->insert('appraisal_commission_minutes', ['commission_id' => $commission, 'version_no' => 1, 'body' => 'Minutes', 'member_snapshot' => '{}']);

        return compact('case', 'run', 'step', 'mission', 'report', 'commission', 'minutes', 'actorId');
    }

    private function contractGraph(int $actorId = 2): array
    {
        $graph = $this->graph($actorId);
        $suffix = (string) Str::uuid();
        $artwork = $this->insert('appraisal_artworks', ['public_id' => $suffix, 'category_id' => 1, 'display_title' => 'Contract artwork']);
        $certificate = $this->insert('appraisal_certificates', ['case_id' => $graph['case'], 'artwork_id' => $artwork,
            'version_no' => 1, 'number' => 'SIGN-'.$suffix, 'report_id' => $graph['report'], 'result_snapshot' => '{}',
            'issued_at' => self::TIME, 'issuance_key' => 'sign:certificate:'.$suffix]);
        $request = $this->insert('appraisal_service_requests', ['artwork_id' => $artwork, 'origin_case_id' => $graph['case'],
            'certificate_id' => $certificate, 'type' => 'auction', 'requested_by' => 2, 'followup_user_id' => 1, 'request_key' => 'sign:request:'.$suffix]);
        $contract = $this->insert('appraisal_contract_versions', ['case_id' => $graph['case'], 'run_id' => $graph['run'],
            'service_request_id' => $request, 'certificate_id' => $certificate, 'version_no' => 1, 'body' => 'Offered contract',
            'terms_snapshot' => '{}', 'content_digest' => $this->digest, 'state' => 'offered', 'created_by' => 1, 'offered_at' => self::TIME]);

        return $graph + ['contract' => $contract, 'contract_applicant' => $contract, 'contract_ravi' => $contract];
    }

    private function prepare(array $graph): callable
    {
        return function (CaseFile $case) use ($graph): array {
            self::assertGreaterThan(0, DB::transactionLevel());
            self::assertSame($graph['case'], (int) $case->id);
            if (isset($graph['contract'])) {
                ContractVersion::whereKey($graph['contract'])->lockForUpdate()->firstOrFail();
            } else {
                ReportVersion::whereKey($graph['report'])->lockForUpdate()->firstOrFail();
            }

            return ['digest' => $this->digest, 'capacity' => ['case_id' => $case->id, 'mission_id' => $graph['mission'], 'actor_id' => $graph['actorId']]];
        };
    }

    private function request(array $graph, string $session = 'current-session', string $target = 'report'): SignatureChallenge
    {
        return $this->signing->request($graph['case'], $target, $graph[$target], $graph['actorId'], $session, $this->prepare($graph));
    }

    private function confirm(array $graph, SignatureChallenge $challenge, ?string $code = null, string $session = 'current-session', ?callable $finalize = null, string $target = 'report'): Signature
    {
        return $this->signing->confirm($graph['case'], $target, $graph[$target], $graph['actorId'], $session, $challenge->id,
            $code ?? $this->sms->code($challenge->id), $this->prepare($graph), $finalize ?? static function (): void {});
    }

    private function invalid(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('An invalid signature verification was accepted.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('code', $error->errors());
            self::assertSame(0, DB::transactionLevel());
        }
    }

    public function test_request_binds_hidden_hashed_code_to_document_mobile_user_and_session(): void
    {
        $challenge = $this->request($graph = $this->graph());
        $raw = DB::table('appraisal_signature_challenges')->find($challenge->id);
        self::assertTrue(Hash::check($this->sms->code($challenge->id), $raw->code_hash));
        self::assertSame($graph['report'], (int) $challenge->report_id);
        self::assertSame('expert', $challenge->party);
        self::assertSame(hash('sha256', 'current-session'), $raw->session_hash);
        self::assertSame($this->digest, $raw->content_digest);
        self::assertSame('+989120000000', $challenge->destination_snapshot);
        self::assertNotSame('+989120000000', $raw->destination_snapshot);
        self::assertSame('sent', $challenge->delivery_state);
        self::assertSame(300, $challenge->expires_at->getTimestamp() - now()->getTimestamp());
        foreach (['code', 'code_hash', 'session_hash', 'content_digest', 'destination_snapshot', 'destination_digest'] as $hidden) {
            self::assertArrayNotHasKey($hidden, $challenge->toArray());
        }
        self::assertSame(0, Signature::count());
        self::assertSame([0], $this->sms->transactionLevels);
    }

    public function test_confirmation_consumes_once_and_finalizes_atomically_with_encrypted_evidence(): void
    {
        $challenge = $this->request($graph = $this->graph());
        $calls = 0;
        $finalize = function (Signature $signature) use (&$calls, $challenge, $graph): void {
            $calls++;
            self::assertGreaterThan(0, DB::transactionLevel());
            self::assertNotNull($challenge->fresh()->used_at);
            self::assertSame(1, Signature::where('challenge_id', $signature->challenge_id)->count());
            ReportVersion::findOrFail($graph['report'])->forceFill(['state' => 'signed', 'signed_at' => now(), 'content_digest' => $this->digest])->save();
        };
        $signature = $this->confirm($graph, $challenge, finalize: $finalize);
        self::assertSame($graph['mission'], $signature->capacity_snapshot['mission_id']);
        self::assertSame('sms_otp', $signature->evidence['method']);
        self::assertArrayNotHasKey('code', $signature->evidence);
        self::assertArrayNotHasKey('code_hash', $signature->evidence);
        self::assertStringNotContainsString('+989120000000', DB::table('appraisal_signatures')->value('evidence'));
        self::assertSame('signed', ReportVersion::findOrFail($graph['report'])->state);
        self::assertSame($signature->id, $this->confirm($graph, $challenge, finalize: $finalize)->id);
        self::assertSame(1, $calls);
        self::assertSame(1, Signature::count());
    }

    public function test_wrong_attempts_commit_and_exhaustion_blocks_even_the_right_code(): void
    {
        $challenge = $this->request($graph = $this->graph());
        for ($count = 1; $count <= SignatureChallenges::MAX_ATTEMPTS; $count++) {
            $this->invalid(fn () => $this->confirm($graph, $challenge, '000000'));
            self::assertSame($count, $challenge->fresh()->attempts);
        }
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        self::assertSame(5, $challenge->fresh()->attempts);
        self::assertNull($challenge->fresh()->used_at);
        self::assertSame(0, Signature::count());
    }

    public function test_expiration_session_and_document_changes_reject_correct_code(): void
    {
        $challenge = $this->request($graph = $this->graph());
        $this->invalid(fn () => $this->confirm($graph, $challenge, session: 'other-session'));
        $this->digest = hash('sha256', 'Changed document');
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        $this->digest = hash('sha256', 'Original document');
        Carbon::setTestNow(now()->addSeconds(SignatureChallenges::EXPIRES_IN));
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        self::assertSame(3, $challenge->fresh()->attempts);
        self::assertSame(0, Signature::count());
    }

    public function test_current_mobile_must_match_the_verified_destination_snapshot(): void
    {
        $challenge = $this->request($graph = $this->graph());
        DB::table('users')->where('id', 1)->update(['mobile' => '+989121111111']);
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        self::assertSame(1, $challenge->fresh()->attempts);
        self::assertSame(0, Signature::count());
    }

    public function test_restricted_unverified_and_trashed_signers_cannot_request_or_confirm(): void
    {
        $graph = $this->graph();
        foreach (['restricted_at' => self::TIME, 'mobile_verified_at' => null, 'deleted_at' => self::TIME] as $attribute => $value) {
            DB::table('users')->where('id', 1)->update([$attribute => $value]);
            try {
                $this->request($graph);
                self::fail('An unavailable signer requested a code.');
            } catch (AuthorizationException) {
                self::assertSame(0, SignatureChallenge::count());
            }
            DB::table('users')->where('id', 1)->update([$attribute => $attribute === 'mobile_verified_at' ? self::TIME : null]);
        }
        $challenge = $this->request($graph);
        DB::table('users')->where('id', 1)->update(['restricted_at' => self::TIME]);
        $this->expectException(AuthorizationException::class);
        $this->confirm($graph, $challenge);
    }

    public function test_request_quota_is_per_user_across_cases_and_replacements_supersede_old_codes(): void
    {
        $first = $this->request($firstGraph = $this->graph());
        $secondGraph = $this->graph();
        try {
            $this->request($secondGraph);
            self::fail('A new case bypassed the user request interval.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('signature', $error->errors());
        }
        $other = $this->request($this->graph(2));
        self::assertSame(2, (int) $other->user_id);
        Carbon::setTestNow(now()->addSeconds(60));
        $replacement = $this->request($firstGraph, 'new-session');
        self::assertNotNull($first->fresh()->superseded_at);
        $this->invalid(fn () => $this->confirm($firstGraph, $first));
        self::assertSame($replacement->id, $this->confirm($firstGraph, $replacement, session: 'new-session')->challenge_id);
    }

    public function test_request_hourly_quota_remains_after_expired_and_failed_challenges(): void
    {
        $graph = $this->graph();
        $this->sms->outcome = 'failed';
        for ($count = 0; $count < SignatureChallenges::HOURLY_LIMIT; $count++) {
            try {
                $this->request($graph);
                self::fail('A definitely failed transport returned a usable challenge.');
            } catch (SmsDeliveryException) {
                self::assertSame($count + 1, SignatureChallenge::count());
            }
            Carbon::setTestNow(now()->addSeconds(61));
        }
        $this->expectException(ValidationException::class);
        $this->request($graph);
    }

    public function test_uncertain_transport_keeps_the_received_code_valid_without_resending(): void
    {
        $this->sms->outcome = 'uncertain';
        $challenge = $this->request($graph = $this->graph());
        self::assertSame('uncertain', $challenge->delivery_state);
        self::assertSame($challenge->id, $this->confirm($graph, $challenge)->challenge_id);
        self::assertCount(1, $this->sms->messages);
    }

    public function test_definitely_unsent_and_skipped_codes_stay_invalid_and_errors_are_sanitized(): void
    {
        foreach (['failed', 'skipped', 'unexpected'] as $outcome) {
            $graph = $this->graph();
            $this->sms->outcome = $outcome;
            try {
                $this->request($graph);
                self::fail('A definitely unsent challenge was accepted.');
            } catch (SmsDeliveryException $error) {
                self::assertNull($error->getPrevious());
                self::assertStringNotContainsString('Private transport payload', $error->getMessage());
            }
            $challenge = SignatureChallenge::where('report_id', $graph['report'])->firstOrFail();
            self::assertSame('failed', $challenge->delivery_state);
            $this->invalid(fn () => $this->confirm($graph, $challenge));
            Carbon::setTestNow(now()->addSeconds(61));
        }
        self::assertSame(0, Signature::count());
    }

    public function test_committed_core_delivery_recovers_a_crash_before_challenge_state_update(): void
    {
        $challenge = $this->request($graph = $this->graph());
        DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update(['delivery_state' => 'pending']);
        self::assertSame($challenge->id, $this->confirm($graph, $challenge)->challenge_id);
        self::assertSame('sent', $challenge->fresh()->delivery_state);
    }

    public function test_pending_unsent_and_legacy_unbound_challenges_cannot_sign(): void
    {
        $challenge = $this->request($graph = $this->graph());
        DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update(['delivery_state' => 'pending']);
        DB::table('sms_logs')->where('id', $challenge->sms_log_id)->update(['status' => 'queued']);
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        DB::table('sms_logs')->where('id', $challenge->sms_log_id)->update(['status' => 'accepted']);
        DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update(['destination_snapshot' => null, 'destination_digest' => null]);
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        self::assertSame(0, Signature::count());
    }

    public function test_finalize_failure_rolls_back_signature_and_consumption_then_allows_a_real_retry(): void
    {
        $challenge = $this->request($graph = $this->graph());
        try {
            $this->confirm($graph, $challenge, finalize: static fn () => throw new DomainException('Document finalization failed.'));
            self::fail('A failed document finalization committed.');
        } catch (DomainException) {
            self::assertSame(0, Signature::count());
            self::assertNull($challenge->fresh()->used_at);
            self::assertSame(0, $challenge->fresh()->attempts);
        }
        self::assertSame($challenge->id, $this->confirm($graph, $challenge)->challenge_id);
    }

    public function test_malformed_persisted_code_hash_fails_closed_and_still_commits_attempts(): void
    {
        $challenge = $this->request($graph = $this->graph());
        DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update(['code_hash' => 'invalid-legacy-format']);
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        self::assertSame(1, $challenge->fresh()->attempts);
        self::assertSame(0, Signature::count());
    }

    public function test_committed_transport_result_survives_a_later_unexpected_local_exception(): void
    {
        $this->sms->outcome = 'accepted_then_error';
        $challenge = $this->request($graph = $this->graph());
        self::assertSame('sent', $challenge->delivery_state);
        self::assertSame($challenge->id, $this->confirm($graph, $challenge)->challenge_id);
    }

    public function test_exact_replay_after_expiry_requires_current_authorization_and_same_identity(): void
    {
        $challenge = $this->request($graph = $this->graph());
        $signature = $this->confirm($graph, $challenge);
        Carbon::setTestNow(now()->addHour());
        self::assertSame($signature->id, $this->confirm($graph, $challenge)->id);
        $this->signing->authorizeReplay($signature, 1, 'current-session');
        $this->invalid(fn () => $this->confirm($graph, $challenge, session: 'other-session'));
        try {
            $this->signing->confirm($graph['case'], 'report', $graph['report'], 1, 'current-session', $challenge->id, $this->sms->code($challenge->id),
                static fn () => throw new AuthorizationException('Domain authority revoked.'), static function (): void {});
            self::fail('A replay bypassed current document authorization.');
        } catch (AuthorizationException) {
            self::assertSame(1, Signature::count());
        }
        DB::table('users')->where('id', 1)->update(['mobile' => '+989121111111']);
        $this->expectException(AuthorizationException::class);
        $this->signing->authorizeReplay($signature, 1, 'current-session');
    }

    public function test_replay_helper_rejects_another_session_and_another_signer(): void
    {
        $challenge = $this->request($graph = $this->graph());
        $signature = $this->confirm($graph, $challenge);
        foreach ([[1, 'other-session'], [2, 'current-session']] as [$actor, $session]) {
            try {
                $this->signing->authorizeReplay($signature, $actor, $session);
                self::fail('A foreign replay was accepted.');
            } catch (AuthorizationException) {
                self::assertSame(1, Signature::count());
            }
        }
    }

    public function test_outer_transactions_are_rejected_before_sms_or_verification(): void
    {
        $challenge = $this->request($graph = $this->graph());
        DB::beginTransaction();
        foreach ([fn () => $this->request($graph), fn () => $this->confirm($graph, $challenge)] as $command) {
            try {
                $command();
                self::fail('An outer transaction was accepted.');
            } catch (DomainException) {
                self::assertSame(1, DB::transactionLevel());
            }
        }
        DB::rollBack();
        self::assertCount(1, $this->sms->messages);
        self::assertSame(0, $challenge->fresh()->attempts);
    }

    public function test_contract_parties_can_each_sign_once_and_replay_their_own_signature(): void
    {
        $applicant = $this->contractGraph();
        $ravi = array_replace($applicant, ['actorId' => 1]);
        $applicantChallenge = $this->request($applicant, 'applicant-session', 'contract_applicant');
        $applicantSignature = $this->confirm($applicant, $applicantChallenge, session: 'applicant-session', target: 'contract_applicant');
        // A signature by the applicant does not make the Ravi party unavailable.
        $raviChallenge = $this->request($ravi, 'ravi-session', 'contract_ravi');
        $raviSignature = $this->confirm($ravi, $raviChallenge, session: 'ravi-session', target: 'contract_ravi');
        foreach ([['contract_applicant', 'applicant', $applicant, $applicantChallenge, $applicantSignature, 'applicant-session'],
            ['contract_ravi', 'ravi', $ravi, $raviChallenge, $raviSignature, 'ravi-session']] as [$purpose, $party, $graph, $challenge, $signature, $session]) {
            self::assertSame($purpose, $challenge->purpose);
            self::assertSame($party, $challenge->party);
            self::assertSame($party, $signature->party);
            self::assertSame($graph['contract'], (int) $signature->contract_id);
            self::assertNull($signature->report_id);
            self::assertNull($signature->minutes_id);
            self::assertSame('appraisal_contract_signature', SmsLog::findOrFail($challenge->sms_log_id)->channel);
            self::assertSame($signature->id, $this->confirm($graph, $challenge, session: $session, target: $purpose)->id);
            $this->signing->authorizeReplay($signature, $graph['actorId'], $session);
            try {
                $this->request($graph, $session, $purpose);
                self::fail('A party requested a second signature for the same contract.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('signature', $error->errors());
            }
        }
        self::assertSame(2, Signature::where('contract_id', $applicant['contract'])->count());
        self::assertSame([0, 0], $this->sms->transactionLevels);
        self::assertCount(2, $this->sms->messages);
    }

    public function test_contract_replacement_only_supersedes_the_same_party_after_domain_authorization(): void
    {
        $applicant = $this->contractGraph();
        $ravi = array_replace($applicant, ['actorId' => 1]);
        $raviChallenge = $this->request($ravi, 'ravi-session', 'contract_ravi');
        $original = $this->request($applicant, 'applicant-session', 'contract_applicant');
        self::assertNull($raviChallenge->fresh()->superseded_at);
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $this->signing->request($applicant['case'], 'contract_applicant', $applicant['contract'], 2, 'new-session',
                static fn () => throw new AuthorizationException('Current contract domain authority revoked.'));
            self::fail('A contract code bypassed the domain prepare authorization.');
        } catch (AuthorizationException) {
            self::assertSame(2, SignatureChallenge::count());
            self::assertNull($original->fresh()->superseded_at);
            self::assertNull($raviChallenge->fresh()->superseded_at);
        }
        $replacement = $this->request($applicant, 'new-session', 'contract_applicant');
        self::assertNotNull($original->fresh()->superseded_at);
        self::assertNull($raviChallenge->fresh()->superseded_at);
        $this->invalid(fn () => $this->confirm($applicant, $original, session: 'applicant-session', target: 'contract_applicant'));
        self::assertSame($replacement->id, $this->confirm($applicant, $replacement, session: 'new-session', target: 'contract_applicant')->challenge_id);
        self::assertSame($raviChallenge->id, $this->confirm($ravi, $raviChallenge, session: 'ravi-session', target: 'contract_ravi')->challenge_id);
    }

    public function test_contract_codes_cannot_cross_party_user_session_digest_or_verified_phone(): void
    {
        $applicant = $this->contractGraph();
        $ravi = array_replace($applicant, ['actorId' => 1]);
        $applicantChallenge = $this->request($applicant, 'applicant-session', 'contract_applicant');
        $raviChallenge = $this->request($ravi, 'ravi-session', 'contract_ravi');
        foreach ([[$applicant, 'contract_applicant', $applicantChallenge, $raviChallenge, 'applicant-session'],
            [$ravi, 'contract_ravi', $raviChallenge, $applicantChallenge, 'ravi-session']] as [$graph, $purpose, $challenge, $foreign, $session]) {
            $this->invalid(fn () => $this->confirm($graph, $foreign, session: $session, target: $purpose));
            $this->invalid(fn () => $this->confirm(array_replace($graph, ['actorId' => $graph['actorId'] === 1 ? 2 : 1]), $challenge, session: $session, target: $purpose));
            self::assertSame(0, $challenge->fresh()->attempts);
            $this->invalid(fn () => $this->confirm($graph, $challenge, session: 'foreign-session', target: $purpose));
            $this->invalid(fn () => $this->confirm($graph, $challenge, '000000', session: $session, target: $purpose));
            $originalDigest = $this->digest;
            $this->digest = hash('sha256', 'Changed contract terms');
            $this->invalid(fn () => $this->confirm($graph, $challenge, session: $session, target: $purpose));
            $this->digest = $originalDigest;
            DB::table('users')->where('id', $graph['actorId'])->update(['mobile' => '+989121111111']);
            $this->invalid(fn () => $this->confirm($graph, $challenge, session: $session, target: $purpose));
            DB::table('users')->where('id', $graph['actorId'])->update(['mobile' => '+989120000000']);
            self::assertSame(4, $challenge->fresh()->attempts);
            self::assertNull($challenge->fresh()->used_at);
            self::assertSame($challenge->id, $this->confirm($graph, $challenge, session: $session, target: $purpose)->challenge_id);
        }
        self::assertSame(2, Signature::count());
    }

    public function test_contract_replay_requires_exact_purpose_party_document_and_identity_bindings(): void
    {
        $graph = $this->contractGraph();
        $other = $this->contractGraph();
        $challenge = $this->request($graph, target: 'contract_applicant');
        $signature = $this->confirm($graph, $challenge, target: 'contract_applicant');
        $original = (array) DB::table('appraisal_signature_challenges')->find($challenge->id);
        Carbon::setTestNow(now()->addHour());
        $this->signing->authorizeReplay($signature, 2, 'current-session');
        foreach ([['purpose' => 'contract_ravi'], ['purpose' => 'contract'], ['party' => 'ravi'],
            ['contract_id' => $other['contract']], ['user_id' => 1], ['content_digest' => hash('sha256', 'Other contract')],
            ['session_hash' => hash('sha256', 'other-session')], ['destination_digest' => hash('sha256', '+989121111111')],
            ['used_at' => null], ['superseded_at' => self::TIME], ['delivery_state' => 'failed']] as $changes) {
            DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update($changes);
            try {
                $this->signing->authorizeReplay($signature, 2, 'current-session');
                self::fail('A contract signature replay accepted a mismatched persisted binding.');
            } catch (AuthorizationException) {
                self::assertSame(1, Signature::count());
            }
            DB::table('appraisal_signature_challenges')->where('id', $challenge->id)->update(array_intersect_key($original, $changes));
        }
        foreach ([[1, 'current-session'], [2, 'other-session']] as [$actor, $session]) {
            try {
                $this->signing->authorizeReplay($signature, $actor, $session);
                self::fail('A foreign contract replay was accepted.');
            } catch (AuthorizationException) {
                self::assertSame(1, Signature::count());
            }
        }
        DB::table('users')->where('id', 2)->update(['mobile' => '+989121111111']);
        $this->expectException(AuthorizationException::class);
        $this->signing->authorizeReplay($signature, 2, 'current-session');
    }

    public function test_contract_targets_reject_documents_from_another_case_on_request_and_confirm(): void
    {
        $graph = $this->contractGraph();
        $other = $this->contractGraph();
        foreach (['contract_applicant', 'contract_ravi'] as $purpose) {
            try {
                $this->signing->request($graph['case'], $purpose, $other['contract'], 2, 'current-session', $this->prepare($graph));
                self::fail('A contract from another case received a code.');
            } catch (AuthorizationException) {
                self::assertSame(0, SignatureChallenge::count());
            }
        }
        $challenge = $this->request($graph, target: 'contract_applicant');
        try {
            $this->signing->confirm($other['case'], 'contract_applicant', $graph['contract'], 2, 'current-session', $challenge->id,
                $this->sms->code($challenge->id), $this->prepare($other), static function (): void {});
            self::fail('A contract from another case was signed.');
        } catch (AuthorizationException) {
            self::assertNull($challenge->fresh()->used_at);
            self::assertSame(0, Signature::count());
        }
    }

    public function test_contract_delivery_preserves_uncertain_and_definitely_unsent_semantics(): void
    {
        foreach (['contract_applicant' => 2, 'contract_ravi' => 1] as $purpose => $actor) {
            foreach (['uncertain', 'failed', 'skipped', 'unexpected', 'accepted_then_error'] as $outcome) {
                $graph = $this->contractGraph($actor);
                $this->sms->outcome = $outcome;
                try {
                    $challenge = $this->request($graph, target: $purpose);
                    self::assertContains($outcome, ['uncertain', 'accepted_then_error']);
                    self::assertSame($outcome === 'uncertain' ? 'uncertain' : 'sent', $challenge->delivery_state);
                    self::assertSame($challenge->id, $this->confirm($graph, $challenge, target: $purpose)->challenge_id);
                } catch (SmsDeliveryException $error) {
                    self::assertContains($outcome, ['failed', 'skipped', 'unexpected']);
                    self::assertNull($error->getPrevious());
                    self::assertStringNotContainsString('Private transport payload', $error->getMessage());
                    $challenge = SignatureChallenge::where('contract_id', $graph['contract'])->firstOrFail();
                    self::assertSame('failed', $challenge->delivery_state);
                    $this->invalid(fn () => $this->confirm($graph, $challenge, target: $purpose));
                    self::assertNull($challenge->fresh()->used_at);
                }
                self::assertSame('appraisal_contract_signature', SmsLog::findOrFail($challenge->sms_log_id)->channel);
                Carbon::setTestNow(now()->addSeconds(61));
            }
        }
        self::assertSame(array_fill(0, 10, 0), $this->sms->transactionLevels);
        self::assertSame(4, Signature::count());
    }

    public function test_generic_contract_purpose_and_cross_case_report_are_rejected(): void
    {
        $graph = $this->graph();
        try {
            $this->signing->request($graph['case'], 'contract', 1, 1, 'current-session', $this->prepare($graph));
            self::fail('A future contract signature path became available.');
        } catch (DomainException) {
            self::assertCount(0, $this->sms->messages);
        }
        $other = $this->graph();
        $this->expectException(AuthorizationException::class);
        $this->signing->request($graph['case'], 'report', $other['report'], 1, 'current-session', $this->prepare($graph));
    }

    public function test_prepare_must_supply_a_digest_and_bounded_capacity(): void
    {
        $graph = $this->graph();
        $this->expectException(DomainException::class);
        $this->signing->request($graph['case'], 'report', $graph['report'], 1, 'current-session', static fn () => ['digest' => 'unfinished', 'capacity' => []]);
    }

    public function test_minutes_are_a_separate_purpose_and_accept_local_digit_entry(): void
    {
        $challenge = $this->request($graph = $this->graph(), target: 'minutes');
        $this->invalid(fn () => $this->confirm($graph, $challenge));
        $digits = strtr($this->sms->code($challenge->id), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
        $signature = $this->confirm($graph, $challenge, $digits, target: 'minutes');
        self::assertSame('commission', $signature->party);
        self::assertSame($graph['minutes'], (int) $signature->minutes_id);
        self::assertNull($signature->report_id);
    }

    public function test_additive_schema_preserves_original_guards_and_refuses_evidence_loss(): void
    {
        $challenge = $this->request($this->graph());
        try {
            SignatureSchema::rollback();
            self::fail('Rollback destroyed signature delivery evidence.');
        } catch (RuntimeException) {
            self::assertNotNull($challenge->fresh());
            self::assertTrue(Schema::hasColumn('appraisal_signature_challenges', 'destination_snapshot'));
        }
        DB::table('appraisal_signature_challenges')->delete();
        $triggers = DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'appraisal_signature_challenges')->orderBy('name')->pluck('sql', 'name')->all();
        SignatureSchema::rollback();
        self::assertFalse(Schema::hasColumn('appraisal_signature_challenges', 'destination_snapshot'));
        SignatureSchema::install();
        self::assertTrue(Schema::hasColumn('appraisal_signature_challenges', 'destination_snapshot'));
        self::assertNotEmpty($triggers);
        self::assertSame($triggers, DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'appraisal_signature_challenges')->orderBy('name')->pluck('sql', 'name')->all());
        self::assertSame([], DB::select('PRAGMA foreign_key_check'));
    }
}

/** Only this in-memory fake boundary may retain the raw OTP for verification tests. */
final class SignatureSmsBoundary
{
    public string $outcome = 'sent';

    public array $messages = [];

    public array $transactionLevels = [];

    public function record(string $channel, string $mobile, array $context): SmsLog
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('SMS transport entered a business transaction.');
        }

        return SmsLog::create(['channel' => $channel, 'mobile' => $mobile, 'status' => 'queued'] + $context);
    }

    public function send(string $channel, string $mobile, array $values, array $context): void
    {
        $this->transactionLevels[] = DB::transactionLevel();
        $this->messages[$context['operation_key']] = $values;
        $status = match ($this->outcome) {
            'sent', 'accepted_then_error' => 'accepted', 'uncertain' => 'uncertain', 'skipped' => 'skipped', default => 'failed',
        };
        // Do not invoke the host's SMS events in this isolated boundary.
        DB::table('sms_logs')->where('operation_key', $context['operation_key'])->update(['status' => $status]);
        if ($this->outcome === 'uncertain') {
            throw new SmsDeliveryException('Private transport payload', uncertain: true);
        }
        if ($this->outcome === 'failed') {
            throw new SmsDeliveryException('Private transport payload');
        }
        if (in_array($this->outcome, ['unexpected', 'accepted_then_error'], true)) {
            throw new RuntimeException('Private transport payload');
        }
    }

    public function code(string $challengeId): string
    {
        return $this->messages['appraisal-signature:'.$challengeId]['code'];
    }
}
