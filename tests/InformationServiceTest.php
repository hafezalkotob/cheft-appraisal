<?php

namespace Cheft\Appraisal\Tests;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\InformationService;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\Hold;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Persistence\Schema\IntakeSchema;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class InformationServiceTest extends IsolatedDatabaseTestCase
{
    private InformationService $information;

    private InformationAuthorizer $authorizer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Schema::table('tickets', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('source')->nullable();
            $table->string('reference')->nullable();
            $table->json('context')->nullable();
            $table->string('status')->default('waiting_customer');
            $table->timestamps();
        });
        Schema::table('ticket_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('is_internal')->default(false);
            $table->text('body')->nullable();
            $table->timestamps();
        });
        DB::table('users')->insert(['id' => 3, 'name' => 'Another reviewer']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = new InformationAuthorizer;
        $this->information = new InformationService(new CaseAccess($this->authorizer));
    }

    private function graph(): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'information-test', 'name' => 'Information test']);
        $version = $this->insert('appraisal_workflow_versions', [
            'workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.intake.v1',
            'policy_snapshot' => '{"entry_step_code":"technical.documents_review"}', 'published_at' => self::TIME,
        ]);
        $originDefinition = $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $version, 'code' => 'technical.documents_review', 'phase_code' => 'technical',
            'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'ravi.technical', 'permission_key' => 'appraisal.review',
        ]);
        foreach (['info.awaiting_customer' => 'wait', 'info.response_review' => 'human'] as $code => $kind) {
            $this->insert('appraisal_workflow_steps', [
                'workflow_version_id' => $version, 'code' => $code, 'phase_code' => 'technical',
                'kind' => $kind, 'scope' => 'information', 'handler_key' => 'ravi.information', 'policy' => '{"is_primary":false}',
            ]);
        }
        $case = $this->insert('appraisal_cases', ['user_id' => 2, 'tracking' => 'INFO-CASE', 'supervisor_id' => 1]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'info-test:main']);
        $form = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'technical']);
        $formId = $form;
        $mission = $this->insert('appraisal_review_missions', [
            'case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId,
            'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Test', 'assigned_at' => self::TIME,
        ]);
        $origin = $this->insert('appraisal_step_instances', [
            'run_id' => $run, 'step_definition_id' => $originDefinition, 'workflow_version_id' => $version,
            'mission_id' => $mission, 'assigned_to' => 1, 'followup_user_id' => 1, 'waiting_party' => 'expert',
            'state' => 'in_progress', 'entered_at' => self::TIME, 'creation_key' => 'info-test:origin',
        ]);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run, 'applicant_form_id' => $formId]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $origin]);

        return compact('case', 'run', 'origin', 'mission', 'version');
    }

    private function ticket(array $g): int
    {
        return $this->insert('tickets', [
            'user_id' => 2, 'assigned_to' => 1, 'source' => 'appraisal-next', 'reference' => (string) $g['case'],
            'context' => json_encode(['origin_instance_id' => $g['origin']], JSON_THROW_ON_ERROR),
        ]);
    }

    private function reply(int $ticketId, int $userId = 2, bool $internal = false): TicketMessage
    {
        return TicketMessage::query()->findOrFail($this->insert('ticket_messages', ['ticket_id' => $ticketId, 'user_id' => $userId, 'is_internal' => $internal]));
    }

    private function open(array $g, int $ticketId, string $key = 'info:open'): InformationRequest
    {
        return $this->information->openForTicket($g['origin'], $ticketId, 1, (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lock_version'), $key);
    }

    private function runVersion(array $g): int
    {
        return (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lock_version');
    }

    public function test_open_preserves_origin_mission_and_primary_and_is_replayable(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $hold = Hold::findOrFail($info->hold_id);
        self::assertSame('main_service', $hold->scope);
        self::assertSame($g['origin'], (int) $hold->origin_instance_id);
        self::assertNull($hold->target_instance_id);
        self::assertSame($g['origin'], (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('primary_step_instance_id'));
        self::assertSame('in_progress', StepInstance::findOrFail($g['origin'])->state);
        self::assertSame($g['mission'], (int) $info->mission_id);
        self::assertSame($info->id, $this->information->openForTicket($g['origin'], $ticket, 1, 0, 'info:open')->id);
        self::assertSame(1, Hold::where('run_id', $g['run'])->count());
        self::assertSame(2, StepInstance::where('run_id', $g['run'])->count());
    }

    public function test_customer_reply_creates_one_review_task_and_never_resolves_the_hold(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $message = $this->reply($ticket);
        $this->information->customerReplied($message);
        $this->information->customerReplied($message);
        self::assertSame('response_review', $info->fresh()->state);
        self::assertNull($info->fresh()->hold->released_at);
        self::assertSame(1, StepInstance::where('parent_instance_id', $g['origin'])->where('state', 'ready')->count());
        self::assertSame(1, StepInstance::where('parent_instance_id', $g['origin'])->where('state', 'completed')->count());
        self::assertSame('in_progress', StepInstance::findOrFail($g['origin'])->state);
    }

    public function test_sufficient_response_releases_only_its_hold_and_keeps_other_obstacles(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $other = $this->open($g, $this->ticket($g), 'info:other');
        $message = $this->reply($ticket);
        $this->information->customerReplied($message);
        $resolved = $this->information->review($info->id, 1, true, $message->id, $this->runVersion($g), 'info:resolve');
        self::assertSame('resolved', $resolved->state);
        self::assertNotNull($resolved->hold->released_at);
        self::assertNull($other->fresh()->hold->released_at);
        self::assertSame($g['origin'], (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('primary_step_instance_id'));
        self::assertSame('in_progress', StepInstance::findOrFail($g['origin'])->state);
        self::assertSame('waiting_customer', Ticket::findOrFail($ticket)->status);
        self::assertSame($info->id, $this->information->review($info->id, 1, true, $message->id, 0, 'info:resolve')->id);
    }

    public function test_insufficient_response_starts_a_fresh_wait_and_rejects_reuse_of_that_message(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $message = $this->reply($ticket);
        $this->information->customerReplied($message);
        $reviewed = $this->information->review($info->id, 1, false, $message->id, $this->runVersion($g), 'info:insufficient');
        self::assertSame('awaiting_customer', $reviewed->state);
        self::assertSame($message->id, (int) $reviewed->last_reviewed_message_id);
        self::assertNull($reviewed->hold->released_at);
        self::assertSame(1, StepInstance::where('parent_instance_id', $g['origin'])->where('state', 'waiting')->count());
        $this->expectException(DomainException::class);
        $this->information->review($info->id, 1, true, $message->id, $this->runVersion($g), 'info:reuse');
    }

    public function test_the_latest_public_owner_message_must_be_reviewed(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $older = $this->reply($ticket);
        $this->reply($ticket);
        $this->expectException(DomainException::class);
        $this->information->review($info->id, 1, true, $older->id, $this->runVersion($g), 'info:stale-message');
    }

    public function test_staff_and_internal_messages_do_not_create_response_work(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $this->information->customerReplied($this->reply($ticket, 1));
        $this->information->customerReplied($this->reply($ticket, 2, true));
        self::assertSame('awaiting_customer', $info->fresh()->state);
        self::assertSame(1, StepInstance::where('parent_instance_id', $g['origin'])->where('state', 'waiting')->count());
    }

    public function test_late_reply_is_recorded_without_reopening_a_closed_origin(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        DB::table('appraisal_step_instances')->where('id', $g['origin'])->update(['state' => 'cancelled', 'ended_at' => self::TIME]);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'closed', 'closure_reason' => 'rejected', 'closed_at' => self::TIME, 'primary_step_instance_id' => null]);
        $message = $this->reply($ticket);
        $this->information->customerReplied($message);
        self::assertSame('awaiting_customer', $info->fresh()->state);
        self::assertSame('cancelled', StepInstance::findOrFail($g['origin'])->state);
        self::assertSame('closed', DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lifecycle'));
        self::assertSame(1, DB::table('appraisal_case_events')->where('kind', 'information.late_reply_recorded')->count());
        self::assertSame(0, StepInstance::where('parent_instance_id', $g['origin'])->where('state', 'ready')->count());
    }

    public function test_a_different_reviewer_cannot_resolve_the_request_even_with_permission(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $message = $this->reply($ticket);
        $this->expectException(DomainException::class);
        $this->information->review($info->id, 3, true, $message->id, $this->runVersion($g), 'info:other-reviewer');
    }

    public function test_ticket_scope_is_checked_before_creating_a_hold(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        DB::table('tickets')->where('id', $ticket)->update(['source' => 'appraisal']);
        $this->expectException(DomainException::class);
        $this->open($g, $ticket);
    }

    public function test_stale_run_version_does_not_create_an_information_request(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $this->open($g, $ticket);
        $this->expectException(ValidationException::class);
        $this->information->openForTicket($g['origin'], $this->ticket($g), 1, 0, 'info:stale');
    }

    public function test_missing_permission_blocks_open(): void
    {
        $g = $this->graph();
        $this->authorizer->deny = 'appraisal.cases.information.request';
        $this->expectException(AuthorizationException::class);
        $this->open($g, $this->ticket($g));
    }

    public function test_core_ticket_resolution_reviews_without_writing_the_ticket(): void
    {
        $g = $this->graph();
        $ticket = $this->ticket($g);
        $info = $this->open($g, $ticket);
        $this->reply($ticket);
        $this->information->reviewFromTicket(Ticket::findOrFail($ticket), User::findOrFail(1));
        self::assertSame('resolved', $info->fresh()->state);
        self::assertSame('waiting_customer', Ticket::findOrFail($ticket)->status);
    }

    public function test_additive_intake_reference_upgrade_is_repeatable_with_explicit_foreign_keys(): void
    {
        IntakeSchema::rollback();
        self::assertFalse(Schema::hasColumn('appraisal_cases', 'initial_workflow_version_id'));
        self::assertFalse(Schema::hasColumn('appraisal_review_missions', 'submission_id'));
        IntakeSchema::install();
        IntakeSchema::install();
        self::assertTrue(Schema::hasColumn('appraisal_cases', 'initial_workflow_version_id'));
        self::assertTrue(collect(Schema::getForeignKeys('appraisal_review_missions'))->contains(fn ($key): bool => $key['columns'] === ['submission_id'] && $key['foreign_table'] === 'appraisal_applicant_submissions'));
    }

    public function test_intake_reference_rollback_refuses_pinned_case_history(): void
    {
        $g = $this->graph();
        DB::table('appraisal_cases')->where('id', $g['case'])->update(['initial_workflow_version_id' => $g['version']]);
        $this->expectException(\RuntimeException::class);
        IntakeSchema::rollback();
    }
}

final class InformationAuthorizer implements WorkflowAuthorizer
{
    public ?string $deny = null;

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId < 1 || $ability === $this->deny) {
            throw new AuthorizationException('Denied by test authorizer.');
        }
    }

    public function knownAbility(string $ability): bool
    {
        return true;
    }
}
