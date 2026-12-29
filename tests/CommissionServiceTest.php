<?php

namespace Cheft\Appraisal\Tests;

use App\Models\SmsLog;
use App\Sms\SmsManager;
use Carbon\CarbonImmutable;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Commission;
use Cheft\Appraisal\Models\Next\CommissionMember;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Persistence\Schema\SignatureSchema;
use Cheft\Appraisal\Review\CommissionService;
use Cheft\Appraisal\Review\ResultService;
use Cheft\Appraisal\Review\ReviewRuntime;
use Cheft\Appraisal\Review\ReviewWork;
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

final class CommissionServiceTest extends IsolatedDatabaseTestCase
{
    private CommissionService $commissions;

    private CommissionAuthorizer $authorizer;

    private object $sms;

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
        DB::table('users')->insert([
            ['id' => 3, 'name' => 'Chair', 'mobile' => '09120000003', 'mobile_verified_at' => self::TIME],
            ['id' => 4, 'name' => 'Other expert', 'mobile' => '09120000004', 'mobile_verified_at' => self::TIME],
            ['id' => 5, 'name' => 'Unqualified expert', 'mobile' => '09120000005', 'mobile_verified_at' => self::TIME],
        ]);
        foreach ([3, 4] as $userId) {
            DB::table('appraisal_category_experts')->insert(['category_id' => 1, 'user_id' => $userId, 'added_by' => 1, 'active' => true]);
        }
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
        $this->authorizer = new CommissionAuthorizer;
        $access = new CaseAccess($this->authorizer);
        app()->instance(CaseAccess::class, $access);
        $registry = new RuntimeRegistry;
        // Commission invariants are exercised here; result routing has its own integration tests.
        $registry->registerRuntime(ReviewRuntime::CONTRACT)->registerHandler(ReviewRuntime::CONTRACT, 'test.review', 1, new class implements StepHandler
        {
            public function enter(ExecutionContext $context): void {}

            public function validate(ExecutionContext $context, string $action, array $input): void {}
        });
        app()->instance(WorkflowEngine::class, new WorkflowEngine($registry, $this->authorizer));
        app()->instance(ResultService::class, new class
        {
            public function signedMinutes(CommissionMinutes $minutes, int $actorId, string $key): void
            {
                [$case, $run, $step] = ReviewWork::lock((int) $minutes->commission->case_id);
                ReviewWork::advance($case, $run, $step, $actorId, $minutes->conclusion === 'positive' ? 'minutes_positive' : 'minutes_negative', $key,
                    ['minutes_id' => (int) $minutes->id, 'reason' => $minutes->body]);
            }
        });
        $this->sms = new class
        {
            public string $code = '';

            private ?SmsLog $log = null;

            public function record(string $purpose, string $mobile, array $context): SmsLog
            {
                $id = DB::table('sms_logs')->insertGetId(['status' => 'accepted']);

                return $this->log = SmsLog::findOrFail($id);
            }

            public function send(string $purpose, string $mobile, array $variables, array $context): SmsLog
            {
                $this->code = $variables['code'];

                return $this->log;
            }
        };
        app()->instance(SmsManager::class, $this->sms);
        $this->commissions = new CommissionService($access, new SignatureChallenges);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function graph(string $code = 'technical.negative_decision'): array
    {
        $serial = ++self::$serial;
        $workflow = $this->insert('appraisal_workflows', ['code' => 'commission-'.$serial, 'name' => 'Commission fixture']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published',
            'runtime_contract' => ReviewRuntime::CONTRACT, 'policy_snapshot' => json_encode(['entry_step_code' => $code, 'supervisor_id' => 1]), 'published_at' => self::TIME]);
        $definitions = [];
        foreach (['technical.negative_decision', 'technical.appeal_review', 'technical.result_review', 'commission.minutes', 'result.choice'] as $stepCode) {
            $definitions[$stepCode] = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => $stepCode,
                'phase_code' => 'technical', 'kind' => 'wait', 'scope' => 'main_service', 'handler_key' => 'test.review', 'policy' => '[]']);
        }
        foreach (['technical.negative_decision', 'technical.appeal_review', 'technical.result_review'] as $from) {
            $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $definitions[$from],
                'action_key' => 'open_commission', 'target_kind' => 'step', 'to_step_id' => $definitions['commission.minutes']]);
        }
        foreach (['minutes_positive' => 'result.choice', 'minutes_negative' => 'technical.negative_decision'] as $action => $to) {
            $this->insert('appraisal_workflow_transitions', ['workflow_version_id' => $version, 'from_step_id' => $definitions['commission.minutes'],
                'action_key' => $action, 'target_kind' => 'step', 'to_step_id' => $definitions[$to]]);
        }
        $artwork = $this->insert('appraisal_artworks', ['public_id' => 'commission-artwork-'.$serial, 'category_id' => 1, 'display_title' => 'Painting']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'commission-form-'.$serial]);
        $formId = $form;
        $case = $this->insert('appraisal_cases', ['tracking' => 'COMMISSION-'.$serial, 'user_id' => 2, 'artwork_id' => $artwork, 'category_id' => 1,
            'applicant_form_id' => $formId, 'expert_form_id' => $formId, 'initial_workflow_version_id' => $version, 'supervisor_id' => 1]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'commission-run-'.$serial]);
        $step = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $definitions[$code], 'workflow_version_id' => $version,
            'assigned_to' => 1, 'followup_user_id' => 1, 'waiting_party' => 'staff', 'entered_at' => self::TIME, 'creation_key' => 'commission-step-'.$serial]);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $step]);

        return compact('case', 'run', 'step', 'version');
    }

    private function create(array $g, array $replace = [], ?string $key = null): Commission
    {
        $run = WorkflowRun::findOrFail($g['run']);

        return $this->commissions->create($g['case'], 1, $run->lock_version, $run->primaryStep->lock_version, $key ?? 'commission-create-'.$g['case'],
            array_replace(['reason' => 'Resolve incompatible technical findings', 'chair_id' => 3, 'members' => [['user_id' => 3], ['user_id' => 4]]], $replace));
    }

    private function save(array $g, Commission $commission, array $replace = [], int $actorId = 3, ?string $key = null): CommissionMinutes
    {
        $run = WorkflowRun::findOrFail($g['run']);
        $minutes = $commission->minutes()->reorder()->latest('version_no')->first();
        $input = ['body' => 'The commission examined every previous finding and supporting evidence.', 'conclusion' => 'positive', 'authenticity_result' => 'authentic', 'valuation_rial' => 2000000,
            'members' => [['user_id' => 3, 'opinion' => 'positive', 'note' => 'Original materials'], ['user_id' => 4, 'opinion' => 'negative', 'note' => 'Dissent recorded']],
            'minutes_id' => $minutes?->id, 'document_token' => $minutes ? $this->commissions->digest($commission, $minutes) : null];

        return $this->commissions->saveMinutes($g['case'], $commission->id, $actorId, $run->lock_version, $run->primaryStep->lock_version,
            $key ?? 'commission-save-'.$g['case'].'-'.$run->lock_version, array_replace($input, $replace));
    }

    public function test_creation_records_mandate_distinct_members_and_current_chair_without_automatic_tally(): void
    {
        $g = $this->graph('technical.result_review');
        $commission = $this->create($g, [], 'create-repeat');
        self::assertSame('active', $commission->state);
        self::assertSame(2, $commission->members()->count());
        self::assertSame('review.open_commission', $commission->sourceDecision->type);
        self::assertSame('commission.minutes', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
        self::assertSame(3, (int) WorkflowRun::findOrFail($g['run'])->primaryStep->assigned_to);
        self::assertSame($commission->id, $this->create($g, [], 'create-repeat')->id);
        $minutes = $this->save($g, $commission);
        self::assertSame('positive', $minutes->conclusion);
        self::assertSame(['positive', 'negative'], array_column($minutes->member_snapshot['members'], 'opinion'));
        self::assertStringNotContainsString('Dissent recorded', DB::table('appraisal_commission_minutes')->where('id', $minutes->id)->value('member_snapshot'));
        self::assertSame($this->commissions->digest($commission, $minutes), $minutes->content_digest);
    }

    public function test_duplicate_or_unqualified_members_and_non_member_chair_are_rejected_atomically(): void
    {
        foreach ([['members' => [['user_id' => 3], ['user_id' => 3]]], ['members' => [['user_id' => 3], ['user_id' => 5]]], ['chair_id' => 5]] as $input) {
            $g = $this->graph();
            try {
                $this->create($g, $input);
                self::fail('Invalid commission membership was accepted.');
            } catch (ValidationException) {
                self::assertFalse(Commission::where('case_id', $g['case'])->exists());
                self::assertSame('technical.negative_decision', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
            }
        }
    }

    public function test_opening_commission_resolves_the_current_appeal_with_its_recorded_mandate(): void
    {
        $g = $this->graph('technical.appeal_review');
        $request = $this->insert('appraisal_action_requests', ['case_id' => $g['case'], 'run_id' => $g['run'], 'origin_instance_id' => $g['step'], 'requested_by' => 2,
            'type' => 'technical_appeal', 'reason' => 'Review the prior finding and enclosed evidence.', 'state' => 'open', 'request_key' => 'commission-appeal-'.$g['case']]);
        $commission = $this->create($g);
        $request = DB::table('appraisal_action_requests')->find($request);
        self::assertSame('resolved', $request->state);
        self::assertSame((int) $commission->source_decision_id, (int) $request->resolved_decision_id);
        self::assertNotNull($request->resolved_at);
    }

    public function test_missing_permission_or_hold_prevents_creation_without_partial_commission(): void
    {
        $g = $this->graph();
        $this->authorizer->denied[] = '1:appraisal.commissions.manage';
        try {
            $this->create($g);
            self::fail('Missing commission management permission was ignored.');
        } catch (AuthorizationException) {
            self::assertFalse(Commission::where('case_id', $g['case'])->exists());
        }
        $this->authorizer->denied = [];
        $this->insert('appraisal_holds', ['run_id' => $g['run'], 'scope' => 'main_service', 'kind' => 'manual', 'reason' => 'Investigate missing information', 'created_by' => 1, 'opened_at' => self::TIME]);
        $this->expectException(DomainException::class);
        $this->create($g);
    }

    public function test_only_chair_may_save_minutes_even_with_assignment_override(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $this->expectException(AuthorizationException::class);
        $this->save($g, $commission, [], 1);
    }

    public function test_minutes_require_exact_member_set_and_stale_document_token_is_rejected(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        try {
            $this->save($g, $commission, ['members' => [['user_id' => 3, 'opinion' => 'positive']]]);
            self::fail('Missing member opinions were silently invented.');
        } catch (ValidationException) {
            self::assertSame(0, $commission->minutes()->count());
        }
        $minutes = $this->save($g, $commission);
        $old = $this->commissions->digest($commission, $minutes);
        $edited = $this->save($g, $commission, ['body' => 'Revised explicit commission finding.']);
        self::assertSame($minutes->id, $edited->id);
        self::assertNotSame($old, $edited->content_digest);
        $this->expectException(ValidationException::class);
        $this->save($g, $commission, ['body' => 'Stale second browser edit', 'document_token' => $old]);
    }

    public function test_recorded_members_cannot_be_replaced_or_deleted(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $member = $commission->members()->firstOrFail();
        try {
            $member->forceFill(['user_id' => 5])->save();
            self::fail('Recorded membership was altered.');
        } catch (LogicException) {
            self::assertSame(3, (int) $member->refresh()->user_id);
        }
        $this->expectException(LogicException::class);
        $member->delete();
    }

    public function test_signing_requires_complete_result_and_current_member_qualifications(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $minutes = $this->save($g, $commission, ['authenticity_result' => 'undetermined']);
        DB::commit();
        $run = WorkflowRun::findOrFail($g['run']);
        try {
            $this->commissions->requestSignature($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $run->lock_version, $run->primaryStep->lock_version);
            self::fail('An unsupported positive result was ready for signature.');
        } catch (ValidationException) {
            self::assertSame('', $this->sms->code);
        }
        $minutes = $this->save($g, $commission, ['authenticity_result' => 'authentic']);
        DB::table('appraisal_category_experts')->where('category_id', 1)->where('user_id', 4)->update(['active' => false]);
        $run->refresh();
        try {
            $this->commissions->requestSignature($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $run->lock_version, $run->primaryStep->lock_version);
            self::fail('Inactive membership was ignored.');
        } catch (ValidationException) {
            self::assertSame('', $this->sms->code);
        } finally {
            DB::table('appraisal_category_experts')->where('category_id', 1)->where('user_id', 4)->update(['active' => true]);
        }
    }

    public function test_signed_minutes_are_bound_to_actual_chair_and_replay_does_not_repeat_result_transition(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $minutes = $this->save($g, $commission);
        $staleMember = $commission->members()->firstOrFail();
        $staleCommission = $commission->fresh();
        DB::commit();
        $run = WorkflowRun::findOrFail($g['run']);
        $challenge = $this->commissions->requestSignature($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $run->lock_version, $run->primaryStep->lock_version);
        self::assertSame('sent', $challenge->delivery_state);
        $signature = $this->commissions->sign($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $challenge->id, $this->sms->code, 'minutes-sign-'.$g['case']);
        self::assertSame(3, (int) $signature->user_id);
        self::assertSame('signed', $minutes->refresh()->state);
        self::assertSame('completed', $commission->refresh()->state);
        self::assertSame('result.choice', WorkflowRun::findOrFail($g['run'])->primaryStep->definition->code);
        $version = WorkflowRun::findOrFail($g['run'])->lock_version;
        $localizedCode = strtr($this->sms->code, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
        self::assertSame($signature->id, $this->commissions->sign($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $challenge->id, $localizedCode, 'minutes-sign-'.$g['case'])->id);
        self::assertSame($version, WorkflowRun::findOrFail($g['run'])->lock_version);
        foreach ([$staleMember, $staleCommission, $minutes] as $record) {
            try {
                $record->forceFill($record instanceof CommissionMember ? ['opinion' => 'negative'] : ($record instanceof Commission ? ['reason' => 'Alter mandate after signature'] : ['body' => 'Alter signed result']))->save();
                self::fail('A finalized or stale document was altered.');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_draft_edit_after_otp_request_invalidates_the_old_code_and_preserves_the_draft(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $minutes = $this->save($g, $commission);
        DB::commit();
        $run = WorkflowRun::findOrFail($g['run']);
        $challenge = $this->commissions->requestSignature($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $run->lock_version, $run->primaryStep->lock_version);
        $code = $this->sms->code;
        $this->save($g, $commission, ['body' => 'The commission amended its finding before signing.']);
        try {
            $this->commissions->sign($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $challenge->id, $code, 'edited-minutes-sign-'.$g['case']);
            self::fail('A code for an older document was accepted.');
        } catch (ValidationException) {
            self::assertSame('draft', $minutes->refresh()->state);
            self::assertFalse(Signature::where('minutes_id', $minutes->id)->exists());
            self::assertSame(1, $challenge->refresh()->attempts);
        }
    }

    public function test_negative_collective_finding_returns_to_supervisory_decision_without_final_rejection(): void
    {
        $g = $this->graph();
        $commission = $this->create($g);
        $minutes = $this->save($g, $commission, ['body' => 'The presented provenance contradicts the inspected original materials.',
            'conclusion' => 'negative', 'authenticity_result' => 'not_authentic', 'valuation_rial' => null]);
        DB::commit();
        $run = WorkflowRun::findOrFail($g['run']);
        $challenge = $this->commissions->requestSignature($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $run->lock_version, $run->primaryStep->lock_version);
        $this->commissions->sign($g['case'], $commission->id, $minutes->id, 3, 'chair-session', $challenge->id, $this->sms->code, 'negative-minutes-sign-'.$g['case']);
        self::assertSame('technical.negative_decision', $run->refresh()->primaryStep->definition->code);
        self::assertSame('active', $run->lifecycle);
        self::assertNull($run->closure_reason);
        self::assertSame('completed', $commission->refresh()->state);
    }
}

final class CommissionAuthorizer implements WorkflowAuthorizer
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
