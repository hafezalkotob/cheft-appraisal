<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\ReleaseAuthorization;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Operations\CustodyService;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class CustodyServiceTest extends IsolatedDatabaseTestCase
{
    private CustodyService $custody;

    private CustodyAuthorizer $authorizer;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('users')->insert(['id' => 3, 'name' => 'Release supervisor']);
        DB::table('users')->insert(['id' => 4, 'name' => 'Discrepancy reviewer']);
        $this->authorizer = new CustodyAuthorizer;
        $this->custody = new CustodyService(new CaseAccess($this->authorizer));
    }

    private function graph(string $lifecycle = 'active'): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'custody-test', 'name' => 'Custody test']);
        $version = $this->insert('appraisal_workflow_versions', [
            'workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.operations.v1',
            'policy_snapshot' => '{}', 'published_at' => self::TIME,
        ]);
        $primaryDefinition = $this->insert('appraisal_workflow_steps', [
            'workflow_version_id' => $version, 'code' => 'technical.documents_review', 'phase_code' => 'technical',
            'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'ravi.intake',
        ]);
        foreach (['custody.return_coordination', 'custody.discrepancy_review'] as $code) {
            $this->insert('appraisal_workflow_steps', [
                'workflow_version_id' => $version, 'code' => $code, 'phase_code' => 'custody', 'kind' => 'human',
                'scope' => 'custody_actual', 'handler_key' => 'ravi.custody', 'handler_version' => 1, 'policy' => '{"is_primary":false}',
            ]);
        }
        $artwork = $this->insert('appraisal_artworks', ['public_id' => '0693de9e-6afd-4593-af2f-000000000001', 'category_id' => 1, 'display_title' => 'Test artwork']);
        $case = $this->insert('appraisal_cases', ['artwork_id' => $artwork, 'user_id' => 2, 'tracking' => 'CUSTODY-CASE', 'supervisor_id' => 3]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => $lifecycle, 'creation_key' => 'custody:main']
            + ($lifecycle === 'closed' ? ['closure_reason' => 'rejected', 'closed_at' => self::TIME] : []));
        $primary = $this->insert('appraisal_step_instances', [
            'run_id' => $run, 'step_definition_id' => $primaryDefinition, 'workflow_version_id' => $version,
            'assigned_to' => 3, 'followup_user_id' => 3, 'waiting_party' => 'expert', 'state' => $lifecycle === 'closed' ? 'completed' : 'in_progress',
            'entered_at' => self::TIME, 'creation_key' => 'custody:origin',
        ]);
        DB::table('appraisal_cases')->where('id', $case)->update(['main_run_id' => $run]);
        DB::table('appraisal_workflow_runs')->where('id', $run)->update(['primary_step_instance_id' => $primary]);

        return compact('case', 'run', 'primary', 'artwork');
    }

    private function facts(bool $discrepancy = false, bool $outgoing = false): array
    {
        $facts = [
            'occurred_at' => now()->toIso8601String(), 'location' => $outgoing ? 'Applicant handover desk' : 'Ravi safe room',
            'giver' => $outgoing ? ['name' => 'Custodian', 'reference' => 'STAFF-1'] : ['name' => 'Applicant private name', 'reference' => 'APPLICANT-2'],
            'receiver' => $outgoing ? ['name' => 'Authorized delegate', 'reference' => 'RECIPIENT-1'] : ['name' => 'Custodian', 'reference' => 'STAFF-1'],
            'confirmation' => ['method' => 'signed_receipt', 'reference' => 'Paper archive 123', 'statement' => 'Receipt of the artwork in the condition described here.', 'confirmed_at' => now()->toIso8601String()],
            'condition' => ['description' => $discrepancy ? 'Visible frame scratch disputed at handover.' : 'Observed frame wear and packaging recorded.', 'has_discrepancy' => $discrepancy],
        ];
        if ($discrepancy) {
            $facts['discrepancy_assignee_id'] = 4;
            $facts['discrepancy_description'] = 'Frame scratch requires review of incoming and outgoing evidence.';
        }

        return $facts;
    }

    private function version(array $g): int
    {
        return (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lock_version');
    }

    private function received(array $g, bool $discrepancy = false): CustodyMovement
    {
        return $this->custody->receive($g['case'], 1, $this->version($g), 'custody:receive', $this->facts($discrepancy));
    }

    private function authorization(array $g, CustodyMovement $received): ReleaseAuthorization
    {
        return $this->custody->authorizeRelease($received->custody_session_id, 3, $this->version($g), 'custody:authorization', [
            'recipient' => ['name' => 'Authorized delegate', 'reference' => 'RECIPIENT-1'],
            'reason' => 'Owner designated the delegate using the recorded authorization document.', 'valid_until' => now()->addDay()->toIso8601String(),
        ]);
    }

    public function test_receipt_is_replayable_unique_and_does_not_change_primary_work(): void
    {
        $g = $this->graph();
        $facts = $this->facts();
        $receipt = $this->custody->receive($g['case'], 1, 0, 'custody:receive', $facts);
        self::assertSame($receipt->id, $this->custody->receive($g['case'], 1, 0, 'custody:receive', $facts)->id);
        self::assertSame('held', $receipt->custodySession->state);
        self::assertSame($receipt->custody_session_id, (int) DB::table('appraisal_artworks')->where('id', $g['artwork'])->value('active_custody_session_id'));
        self::assertStringStartsWith('RAVI-IN-', $receipt->receipt_no);
        self::assertSame($g['primary'], (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('primary_step_instance_id'));
        self::assertSame('in_progress', StepInstance::findOrFail($g['primary'])->state);
        self::assertSame(1, CustodyMovement::count());
        $this->expectException(DomainException::class);
        $this->custody->receive($g['case'], 1, $this->version($g), 'custody:duplicate', $facts);
    }

    public function test_late_actual_receive_and_return_leave_closed_appraisal_closed(): void
    {
        $g = $this->graph('closed');
        $receipt = $this->received($g);
        $authorization = $this->authorization($g, $receipt);
        $facts = $this->facts(false, true);
        $returned = $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:out', $facts);
        self::assertSame('final_return', $returned->kind);
        self::assertSame('returned', $returned->custodySession->state);
        self::assertNotNull($returned->custodySession->closed_at);
        self::assertNull(DB::table('appraisal_artworks')->where('id', $g['artwork'])->value('active_custody_session_id'));
        self::assertSame('closed', DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lifecycle'));
        self::assertSame($g['primary'], (int) DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('primary_step_instance_id'));
        self::assertSame('completed', StepInstance::findOrFail($g['primary'])->state);
        self::assertSame('used', $authorization->fresh()->state);
        self::assertSame($returned->id, $this->custody->release($receipt->custody_session_id, $authorization->id, 1, 2, 'custody:out', $facts)->id);
        self::assertSame(2, CustodyMovement::count());
    }

    public function test_release_requires_distinct_permission_from_issuing_authorization(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        $authorization = $this->authorization($g, $receipt);
        $this->authorizer->denied['1:appraisal.custody.release'] = true;
        try {
            $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:denied', $this->facts(false, true));
            self::fail('Release must require its own permission.');
        } catch (AuthorizationException) {
            self::assertNull($authorization->fresh()->used_at);
            self::assertNull($receipt->custodySession->fresh()->closed_at);
        }
    }

    public function test_release_rejects_mismatched_recipient_and_cannot_reuse_consumed_authorization(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        $authorization = $this->authorization($g, $receipt);
        $wrong = $this->facts(false, true);
        $wrong['receiver']['reference'] = 'ANOTHER-RECIPIENT';
        try {
            $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:wrong', $wrong);
            self::fail('Recipient mismatch must fail.');
        } catch (ValidationException) {
            self::assertNull($authorization->fresh()->used_at);
        }
        $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:out', $this->facts(false, true));
        $this->expectException(DomainException::class);
        $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:reuse', $this->facts(false, true));
    }

    public function test_discrepancy_return_records_actual_exit_without_a_fabricated_healthy_confirmation(): void
    {
        $g = $this->graph('closed');
        $receipt = $this->received($g);
        $authorization = $this->authorization($g, $receipt);
        $facts = $this->facts(true, true);
        $facts['confirmation']['method'] = 'witnessed_refusal';
        $facts['confirmation']['statement'] = 'Recipient took possession and declined to sign; witnessed by two staff in the attached archive record.';
        $returned = $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:damaged-out', $facts);
        $discrepancy = CustodyDiscrepancy::sole();
        self::assertSame($returned->id, $discrepancy->movement_id);
        self::assertSame('open', $discrepancy->state);
        self::assertSame(4, $discrepancy->assigned_to);
        self::assertNotNull($returned->custodySession->closed_at);
        self::assertTrue($returned->condition_snapshot['has_discrepancy']);
        self::assertSame('witnessed_refusal', $returned->receiver_confirmation['method']);
        $side = StepInstance::whereHas('definition', fn ($query) => $query->where('code', 'custody.discrepancy_review'))->sole();
        self::assertSame('ready', $side->state);
        self::assertSame(4, (int) $side->assigned_to);
        self::assertSame('closed', DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lifecycle'));
        $this->custody->resolveDiscrepancy($discrepancy->id, 4, $this->version($g), 'custody:reviewed', 'Incoming photographs and signed receipt were compared; findings archived, no settlement created.');
        self::assertSame('resolved', $discrepancy->fresh()->state);
        self::assertSame('completed', $side->fresh()->state);
        self::assertSame(2, CustodyMovement::count());
        self::assertTrue($returned->fresh()->condition_snapshot['has_discrepancy']);
    }

    public function test_receipt_with_discrepancy_requires_explicit_qualified_reviewer_and_preserves_no_partial_ledger(): void
    {
        $g = $this->graph();
        $this->authorizer->denied['4:appraisal.custody.discrepancy.manage'] = true;
        try {
            $this->received($g, true);
            self::fail('Reviewer must have current discrepancy permission.');
        } catch (AuthorizationException) {
            self::assertSame(0, CustodyMovement::count());
            self::assertSame(0, CustodyDiscrepancy::count());
            self::assertNull(DB::table('appraisal_artworks')->where('id', $g['artwork'])->value('active_custody_session_id'));
        }
    }

    public function test_receipt_facts_are_mandatory_and_stale_version_cannot_create_a_session(): void
    {
        $g = $this->graph();
        $invalid = $this->facts();
        unset($invalid['confirmation']);
        try {
            $this->custody->receive($g['case'], 1, 0, 'custody:invalid', $invalid);
            self::fail('Physical confirmation is mandatory.');
        } catch (ValidationException) {
            self::assertSame(0, CustodyMovement::count());
        }
        $this->expectException(ValidationException::class);
        $this->custody->receive($g['case'], 1, 9, 'custody:stale', $this->facts());
    }

    public function test_receipt_identity_is_separately_hidden_and_applicant_cannot_record_movements(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        $this->authorizer->denied['1:appraisal.cases.identity.view'] = true;
        $view = $this->custody->viewSession($receipt->custody_session_id, 1);
        self::assertNull($view['movements'][0]['giver']);
        self::assertNull($view['movements'][0]['receiver']);
        self::assertNull($view['movements'][0]['confirmation']);
        self::assertSame('Applicant private name', $this->custody->viewSession($receipt->custody_session_id, 2)['movements'][0]['giver']['name']);
        $this->expectException(AuthorizationException::class);
        $this->custody->receive($g['case'], 2, $this->version($g), 'custody:owner', $this->facts());
    }

    public function test_restricted_account_is_rejected_before_authorizer_and_evidence_is_immutable(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        DB::statement('ALTER TABLE users ADD COLUMN restricted_at DATETIME NULL');
        DB::table('users')->where('id', 1)->update(['restricted_at' => self::TIME]);
        try {
            $this->custody->receive($g['case'], 1, 0, 'custody:restricted', $this->facts());
            self::fail('Restricted account must fail before permissive Gate.');
        } catch (AuthorizationException) {
            self::assertSame(1, CustodyMovement::count());
        }
        $receipt->giver_snapshot = ['name' => 'Changed'];
        $this->expectException(LogicException::class);
        $receipt->save();
    }

    public function test_authorization_can_be_revoked_and_replaced_without_inventing_a_movement(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        $authorization = $this->authorization($g, $receipt);
        $this->custody->revokeRelease($authorization->id, 3, $this->version($g), 'custody:revoke', 'Owner changed the designated recipient.');
        self::assertSame('revoked', $authorization->fresh()->state);
        self::assertSame(1, CustodyMovement::count());
        self::assertNull($receipt->custodySession->fresh()->closed_at);
        self::assertSame('cancelled', StepInstance::whereHas('definition', fn ($query) => $query->where('code', 'custody.return_coordination'))->sole()->state);
    }

    public function test_operation_key_cannot_be_reused_with_different_physical_facts(): void
    {
        $g = $this->graph();
        $this->received($g);
        $facts = $this->facts();
        $facts['condition']['description'] = 'Different declared condition';
        $this->expectException(DomainException::class);
        $this->custody->receive($g['case'], 1, 0, 'custody:receive', $facts);
    }

    public function test_expired_or_temporary_authorization_cannot_authorize_a_new_physical_handover(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        try {
            $this->custody->authorizeRelease($receipt->custody_session_id, 3, $this->version($g), 'custody:temporary', [
                'kind' => 'temporary', 'recipient' => ['name' => 'Delegate', 'reference' => 'REF'],
                'reason' => 'Temporary outing has no implemented protocol.', 'valid_until' => now()->addDay()->toIso8601String(),
            ]);
            self::fail('Temporary authorization is not supported.');
        } catch (ValidationException) {
            self::assertSame(0, ReleaseAuthorization::count());
        }
        $authorization = $this->authorization($g, $receipt);
        DB::table('appraisal_release_authorizations')->where('id', $authorization->id)->update(['valid_until' => now()->subDay()]);
        $this->expectException(DomainException::class);
        $this->custody->release($receipt->custody_session_id, $authorization->id, 1, $this->version($g), 'custody:expired', $this->facts(false, true));
    }

    public function test_registrar_cannot_issue_release_without_independent_authority_or_register_another_custodians_exit(): void
    {
        $g = $this->graph();
        $receipt = $this->received($g);
        $this->authorizer->denied['1:appraisal.custody.authorize_release'] = true;
        try {
            $this->custody->authorizeRelease($receipt->custody_session_id, 1, $this->version($g), 'custody:no-authority', [
                'recipient' => ['name' => 'Delegate', 'reference' => 'REF'], 'reason' => 'Return', 'valid_until' => now()->addDay()->toIso8601String(),
            ]);
            self::fail('Registrar permission must not imply release authority.');
        } catch (AuthorizationException) {
            self::assertSame(0, ReleaseAuthorization::count());
        }
        $authorization = $this->authorization($g, $receipt);
        $this->authorizer->denied['4:appraisal.cases.supervise'] = true;
        $this->authorizer->denied['4:appraisal.workflow.override_assignment'] = true;
        $this->expectException(AuthorizationException::class);
        $this->custody->release($receipt->custody_session_id, $authorization->id, 4, $this->version($g), 'custody:other-registrar', $this->facts(false, true));
    }

    public function test_discrepancy_review_requires_current_assignment_and_cannot_rewrite_another_receipt(): void
    {
        $g = $this->graph('closed');
        $receipt = $this->received($g, true);
        $discrepancy = CustodyDiscrepancy::sole();
        $this->authorizer->denied['3:appraisal.workflow.override_assignment'] = true;
        try {
            $this->custody->resolveDiscrepancy($discrepancy->id, 3, $this->version($g), 'custody:wrong-reviewer', 'Reviewed');
            self::fail('Review must remain assigned.');
        } catch (AuthorizationException) {
            self::assertSame('open', $discrepancy->fresh()->state);
            self::assertSame('held', $receipt->custodySession->fresh()->state);
        }
        $this->custody->resolveDiscrepancy($discrepancy->id, 4, $this->version($g), 'custody:correct-reviewer', 'Documents reviewed and factual finding archived.');
        self::assertSame('resolved', $discrepancy->fresh()->state);
        self::assertSame('held', $receipt->custodySession->fresh()->state);
        self::assertSame(1, CustodyMovement::count());
    }

    public function test_restricted_discrepancy_reviewer_is_rejected_before_a_permissive_authorizer(): void
    {
        $g = $this->graph();
        DB::statement('ALTER TABLE users ADD COLUMN restricted_at DATETIME NULL');
        DB::table('users')->where('id', 4)->update(['restricted_at' => self::TIME]);
        try {
            $this->received($g, true);
            self::fail('A restricted reviewer cannot receive new custody work.');
        } catch (AuthorizationException) {
            self::assertSame(0, CustodyMovement::count());
            self::assertSame(0, CustodyDiscrepancy::count());
            self::assertNull(DB::table('appraisal_artworks')->where('id', $g['artwork'])->value('active_custody_session_id'));
        }
    }
}

final class CustodyAuthorizer implements WorkflowAuthorizer
{
    public array $denied = [];

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if ($actorId < 1 || isset($this->denied[$actorId.':'.$ability])) {
            throw new AuthorizationException('Denied by custody test authorizer.');
        }
    }

    public function knownAbility(string $ability): bool
    {
        return true;
    }
}
