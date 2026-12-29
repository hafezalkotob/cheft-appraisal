<?php

namespace Cheft\Appraisal\Tests;

use App\Jobs\SendTicketSms;
use App\Models\SmsLog;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets;
use App\Sms\SmsManager;
use App\Support\TicketSourceRegistry;
use Cheft\Appraisal\Contracts\ContractTickets;
use Cheft\Appraisal\Contracts\ServiceRequests;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\WorkflowRun;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Gate;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Bus\Dispatcher as DispatcherContract;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\BusFake;
use LogicException;

require_once __DIR__.'/ContractRequestsTest.php';

final class ContractTicketsTest extends IsolatedDatabaseTestCase
{
    use ContractRequestFixture;

    private ContractTickets $negotiations;

    private Tickets $tickets;

    private BusFake $bus;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::installContractUsers();
        DB::connection()->setTransactionManager(new DatabaseTransactionsManager);
        Schema::table('tickets', function (Blueprint $t): void {
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('subject');
            $t->string('source')->nullable();
            $t->string('reference')->nullable();
            $t->json('context')->nullable();
            $t->string('status');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });
        Schema::table('ticket_messages', function (Blueprint $t): void {
            $t->unsignedBigInteger('ticket_id');
            $t->unsignedBigInteger('user_id');
            $t->text('body');
            $t->text('attachments')->nullable();
            $t->boolean('is_internal')->default(false);
            $t->timestamps();
        });
        Schema::create('ticket_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->unsignedBigInteger('user_id');
            $t->string('action');
            $t->text('details')->nullable();
            $t->timestamps();
        });
        Schema::table('sms_logs', function (Blueprint $t): void {
            $t->string('channel');
            $t->string('mobile')->nullable();
            $t->string('operation_key')->unique();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('reference')->nullable();
            $t->string('status');
            $t->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContractWork();
        app()->instance(\Illuminate\Contracts\Auth\Access\Gate::class, new Gate(app(), fn () => null));
        app()->instance(TicketSourceRegistry::class, new TicketSourceRegistry);
        $this->bus = new BusFake(new Dispatcher(app()));
        app()->instance(DispatcherContract::class, $this->bus);
        app()->instance(SmsManager::class, new class
        {
            public function record(string $channel, ?string $mobile, array $context): SmsLog
            {
                return SmsLog::create(['channel' => $channel, 'mobile' => $mobile, 'status' => 'queued'] + $context);
            }

            public function send(): never
            {
                throw new \RuntimeException('No SMS transport is permitted in contract ticket tests.');
            }
        });
        $this->tickets = new Tickets;
        $this->negotiations = new ContractTickets($this->access, $this->tickets);
        app()->instance(ContractTickets::class, $this->negotiations);
        $this->negotiations->boot();
    }

    private function draft(array $g): ContractVersion
    {
        $request = (new ServiceRequests($this->access))->request($g['case'], 2, 'auction', 0, 0, 'ticket:request-auction');

        return ContractVersion::create(['case_id' => $g['case'], 'run_id' => $g['run'], 'service_request_id' => $request->id,
            'certificate_id' => $g['certificate'], 'version_no' => 1, 'body' => 'Manually entered legal text',
            'terms_snapshot' => ['ravi_signer' => ['id' => 4]], 'created_by' => 1, 'state' => 'draft']);
    }

    private function offered(array $g, ?ContractVersion $draft = null): array
    {
        $contract = $draft ?? $this->draft($g);
        $ticket = DB::transaction(function () use ($contract): Ticket {
            $ticket = $this->negotiations->prepareDraft($contract, 6);
            $contract->forceFill(['state' => 'offered', 'offered_at' => now()])->save();

            return $ticket;
        });
        DB::table('appraisal_step_instances')->where('id', WorkflowRun::findOrFail($g['run'])->primary_step_instance_id)
            ->update(['step_definition_id' => $g['definitions']['contract.customer_review'], 'assigned_to' => 2, 'waiting_party' => 'applicant']);

        return [$contract->refresh(), $ticket->refresh()];
    }

    public function test_offer_preparation_binds_one_core_ticket_before_freeze_with_scoped_context_and_managed_policy(): void
    {
        $g = $this->contractGraph();
        $draft = $this->draft($g);
        $ticket = DB::transaction(fn () => $this->negotiations->prepareDraft($draft, 6));
        self::assertSame($ticket->id, $draft->fresh()->negotiation_ticket_id);
        self::assertSame($ticket->id, DB::transaction(fn () => $this->negotiations->prepareDraft($draft->refresh(), 1))->id);
        self::assertSame(1, Ticket::count());
        self::assertSame(1, $ticket->messages()->count());
        self::assertSame(1, (int) $ticket->assigned_to);
        self::assertSame(2, (int) $ticket->user_id);
        self::assertSame('appraisal-contract', $ticket->source);
        self::assertSame('contract_negotiation', $ticket->context['kind']);
        self::assertSame($g['case'], $ticket->context['case_id']);
        self::assertSame($g['run'], $ticket->context['run_id']);
        self::assertSame((int) $draft->id, $ticket->context['contract_id']);
        self::assertSame(1, $ticket->context['version_no']);
        self::assertSame(['enforce_access' => true, 'anonymize_staff' => true, 'managed_assignment' => true], $ticket->context['_source_policy']);
        self::assertStringNotContainsString('Manually entered legal text', $ticket->messages()->firstOrFail()->body);
        self::assertSame('queued', SmsLog::firstOrFail()->status);
        $this->bus->assertDispatched(SendTicketSms::class, fn (SendTicketSms $job): bool => $job->afterCommit === true);
        [$offered] = $this->offered($g, $draft);
        $this->rejects(LogicException::class, fn () => $offered->forceFill(['negotiation_ticket_id' => null])->save());
        $this->rejects(DomainException::class, fn () => DB::transaction(fn () => $this->negotiations->prepareDraft($offered->refresh(), 1)));
    }

    public function test_offer_rollback_leaves_no_negotiation_link_ticket_or_notification_intent(): void
    {
        $g = $this->contractGraph();
        $draft = $this->draft($g);
        $this->rejects(DomainException::class, function () use ($draft): void {
            DB::transaction(function () use ($draft): void {
                $this->negotiations->prepareDraft($draft, 1);
                throw new DomainException('Offer failed before commit.');
            });
        });
        self::assertNull($draft->fresh()->negotiation_ticket_id);
        self::assertSame(0, Ticket::count());
        self::assertSame(0, DB::table('ticket_messages')->count());
        self::assertSame(0, SmsLog::count());
    }

    public function test_only_owner_manager_designated_signer_and_authorized_supervisor_can_read_negotiation(): void
    {
        $g = $this->contractGraph();
        [, $ticket] = $this->offered($g);
        foreach ([1, 2, 4, 6] as $id) {
            self::assertTrue($this->tickets->canAccess(User::findOrFail($id), $ticket));
        }
        foreach ([3, 5] as $id) {
            self::assertFalse($this->tickets->canAccess(User::findOrFail($id), $ticket));
        }
        $this->authorizer->permissions[4] = ['appraisal.cases.view'];
        self::assertFalse($this->tickets->canAccess(User::findOrFail(4), $ticket));
        $this->authorizer->permissions[1] = ['appraisal.cases.view'];
        self::assertFalse($this->tickets->canAccess(User::findOrFail(1), $ticket));
        DB::table('users')->where('id', 2)->update(['restricted_at' => self::TIME]);
        self::assertFalse($this->tickets->canAccess(User::findOrFail(2), $ticket));
        $this->rejects(AuthorizationException::class, fn () => $this->negotiations->resolved($ticket, User::findOrFail(5)));
    }

    public function test_old_version_history_remains_accessible_after_closure_but_replies_and_resolution_cannot_change_contract(): void
    {
        $g = $this->contractGraph();
        [$contract, $ticket] = $this->offered($g);
        $contract->forceFill(['state' => 'superseded'])->save();
        ContractVersion::create(['case_id' => $g['case'], 'run_id' => $g['run'], 'service_request_id' => $contract->service_request_id,
            'certificate_id' => $g['certificate'], 'version_no' => 2, 'previous_version_id' => $contract->id,
            'body' => 'New manual version', 'terms_snapshot' => ['ravi_signer' => ['id' => 4]], 'created_by' => 1]);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'closed', 'closed_at' => self::TIME, 'closure_reason' => 'contract_completed']);
        DB::table('appraisal_certificates')->where('id', $g['certificate'])->update(['status' => 'revoked']);
        foreach ([1, 2, 4, 6] as $id) {
            self::assertTrue($this->tickets->canAccess(User::findOrFail($id), $ticket));
        }
        self::assertFalse($this->tickets->canAccess(User::findOrFail(5), $ticket));
        $runBefore = WorkflowRun::findOrFail($g['run'])->getAttributes();
        $contractBefore = $contract->fresh()->getAttributes();
        $caseBefore = CaseFile::findOrFail($g['case'])->getAttributes();
        $this->tickets->reply(User::findOrFail(2), $ticket, 'Historical clarification only.');
        $this->tickets->resolve(User::findOrFail(1), $ticket->refresh());
        self::assertSame('resolved', $ticket->refresh()->status);
        self::assertSame($contractBefore, $contract->fresh()->getAttributes());
        self::assertSame($runBefore, WorkflowRun::findOrFail($g['run'])->getAttributes());
        self::assertSame($caseBefore, CaseFile::findOrFail($g['case'])->getAttributes());
        self::assertSame(0, Signature::count());
        $this->rejects(DomainException::class, fn () => $this->negotiations->open($g['case'], $contract->id, 2, 1, 'ticket:old-version', 'Old version', 'Cannot advance this contract.'));
    }

    public function test_comment_command_replays_exactly_once_and_cannot_reuse_key_for_other_text(): void
    {
        $g = $this->contractGraph();
        [$contract, $ticket] = $this->offered($g);
        $version = WorkflowRun::findOrFail($g['run'])->lock_version;
        $comment = fn (string $body = 'Discuss payment terms') => $this->negotiations->open($g['case'], $contract->id, 2, $version,
            'ticket:comment', 'A question', $body);
        self::assertSame($ticket->id, $comment()->id);
        self::assertSame($ticket->id, $comment()->id);
        self::assertSame(1, Ticket::count());
        self::assertSame(2, $ticket->messages()->count());
        self::assertSame('A question'."\n\n".'Discuss payment terms', $ticket->messages()->latest('id')->firstOrFail()->body);
        self::assertSame('offered', $contract->fresh()->state);
        self::assertSame(0, Signature::count());
        $this->rejects(DomainException::class, fn () => $comment('Different terms'));
        self::assertSame(2, $ticket->messages()->count());
        $this->tickets->resolve(User::findOrFail(1), $ticket);
        self::assertSame($ticket->id, $comment()->id);
        $this->rejects(DomainException::class, fn () => $this->negotiations->open($g['case'], $contract->id, 2, $version,
            'ticket:closed-comment', 'A question', 'A new comment after resolution'));
    }

    public function test_context_must_match_case_run_contract_version_and_applicant(): void
    {
        $g = $this->contractGraph();
        [, $ticket] = $this->offered($g);
        self::assertTrue($this->negotiations->sourceExists($ticket));
        foreach (['run_id', 'case_id', 'contract_id', 'version_no'] as $field) {
            $changed = $ticket->replicate();
            $changed->forceFill(['context' => array_replace($ticket->context, [$field => 999])]);
            self::assertFalse($this->negotiations->canAccess(User::findOrFail(2), $changed));
            self::assertFalse($this->negotiations->sourceExists($changed));
        }
    }
}
