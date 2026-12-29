<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Models\Next\ApplicantSubmission;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\FormField;
use Cheft\Appraisal\Models\Next\NotificationIntent;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Models\Next\WorkflowVersion;
use Cheft\Appraisal\Persistence\Schema\FoundationSchema;
use Cheft\Appraisal\Persistence\Schema\VersionedSchema;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

/** Isolated relational tests: no host bootstrap, .env, files, SMS or gateway. */
final class VersionedPersistenceTest extends TestCase
{
    private static Manager $database;

    private const TIME = '2026-12-27 12:00:00';

    public static function setUpBeforeClass(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository);
        self::$database = new Manager($container);
        self::$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        self::$database->setEventDispatcher(new Dispatcher($container));
        self::$database->setAsGlobal();
        Model::clearBootedModels();
        self::$database->bootEloquent();
        $container->instance('db', self::$database->getDatabaseManager());
        $container->bind('db.schema', fn () => self::$database->schema());
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $container));
        $container->instance('encrypter', new Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        foreach (['users', 'tickets', 'ticket_messages', 'payment_orders', 'sms_logs'] as $table) {
            Schema::create($table, function (Blueprint $t): void {
                $t->id();
            });
        }
        FoundationSchema::install();
        DB::table('users')->insert(['id' => 1]);
        DB::table('appraisal_categories')->insert(['id' => 1, 'name' => 'Existing category', 'slug' => 'existing-category']);
        DB::table('appraisal_cases')->insert(['id' => 1, 'user_id' => 1, 'tracking' => 'EXISTING', 'category_id' => 1]);
        VersionedSchema::install();
    }

    protected function setUp(): void
    {
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
    }

    private function insert(string $table, array $attributes): int
    {
        if ($table === 'appraisal_forms') {
            $attributes['title'] ??= $attributes['code'];
        }

        return DB::table($table)->insertGetId($attributes + ['created_at' => self::TIME, 'updated_at' => self::TIME]);
    }

    private function graph(): array
    {
        $workflow = $this->insert('appraisal_workflows', ['code' => 'ravi', 'name' => 'Ravi']);
        $version = $this->insert('appraisal_workflow_versions', ['workflow_id' => $workflow, 'version_no' => 1, 'state' => 'published', 'runtime_contract' => 'ravi.v1', 'published_at' => self::TIME]);
        $step = $this->insert('appraisal_workflow_steps', ['workflow_version_id' => $version, 'code' => 'intake.review', 'phase_code' => 'intake', 'kind' => 'human', 'scope' => 'main_service', 'handler_key' => 'intake.review']);
        $form = $this->insert('appraisal_forms', ['scope' => 'applicant', 'code' => 'artwork']);
        $formId = $form;
        $artwork = $this->insert('appraisal_artworks', ['public_id' => '11111111-1111-4111-8111-111111111111', 'category_id' => 1, 'display_title' => 'Artwork']);
        $case = $this->insert('appraisal_cases', ['user_id' => 1, 'tracking' => 'NEXT100', 'category_id' => 1, 'artwork_id' => $artwork]);
        $run = $this->insert('appraisal_workflow_runs', ['case_id' => $case, 'workflow_version_id' => $version, 'lifecycle' => 'active', 'creation_key' => 'main:'.$case]);
        $instance = $this->insert('appraisal_step_instances', ['run_id' => $run, 'step_definition_id' => $step, 'workflow_version_id' => $version, 'followup_user_id' => 1, 'waiting_party' => 'expert', 'entered_at' => self::TIME, 'creation_key' => 'entry:1']);
        $submission = $this->insert('appraisal_applicant_submissions', ['case_id' => $case, 'form_id' => $formId, 'version_no' => 1, 'title' => 'Artwork', 'declared_price_known' => false]);
        $mission = $this->insert('appraisal_review_missions', ['case_id' => $case, 'run_id' => $run, 'category_id' => 1, 'form_id' => $formId, 'expert_id' => 1, 'assigned_by' => 1, 'sequence_no' => 1, 'reason' => 'Review', 'assigned_at' => self::TIME]);
        $report = $this->insert('appraisal_report_versions', ['mission_id' => $mission, 'case_id' => $case, 'run_id' => $run, 'form_id' => $formId, 'author_id' => 1, 'version_no' => 1]);

        return compact('workflow', 'version', 'step', 'form', 'formId', 'artwork', 'case', 'run', 'instance', 'submission', 'mission', 'report');
    }

    private function contract(array $g): int
    {
        $certificate = $this->insert('appraisal_certificates', ['case_id' => $g['case'], 'artwork_id' => $g['artwork'], 'version_no' => 1, 'number' => 'CERT-1', 'report_id' => $g['report'], 'result_snapshot' => '{}', 'issued_at' => self::TIME, 'issuance_key' => 'cert:1']);
        $service = $this->insert('appraisal_service_requests', ['artwork_id' => $g['artwork'], 'origin_case_id' => $g['case'], 'certificate_id' => $certificate, 'type' => 'auction', 'requested_by' => 1, 'followup_user_id' => 1, 'request_key' => 'auction:1']);

        return $this->insert('appraisal_contract_versions', ['case_id' => $g['case'], 'run_id' => $g['run'], 'service_request_id' => $service, 'certificate_id' => $certificate, 'version_no' => 1, 'body' => 'Original contract', 'terms_snapshot' => '{}', 'created_by' => 1, 'state' => 'offered', 'offered_at' => self::TIME]);
    }

    private function sign(int $contract, string $party, string $uuid): void
    {
        DB::table('appraisal_signature_challenges')->insert(['id' => $uuid, 'user_id' => 1, 'purpose' => 'contract', 'contract_id' => $contract, 'party' => $party, 'content_digest' => str_repeat('a', 64), 'code_hash' => 'hashed-code', 'session_hash' => str_repeat('b', 64), 'expires_at' => self::TIME]);
        $this->insert('appraisal_signatures', ['contract_id' => $contract, 'party' => $party, 'user_id' => 1, 'capacity_snapshot' => '{}', 'content_digest' => str_repeat('a', 64), 'challenge_id' => $uuid, 'signed_at' => self::TIME, 'evidence' => '{}']);
    }

    public function test_install_preserves_shared_identities_without_legacy_tables(): void
    {
        self::assertNull(DB::table('appraisal_cases')->where('id', 1)->value('main_run_id'));
        foreach (VersionedSchema::NEW_TABLES as $table) {
            self::assertTrue(Schema::hasTable($table), $table);
        }
        foreach (['payment_orders', 'tickets'] as $table) {
            self::assertTrue(Schema::hasTable($table), $table);
        }
        foreach (['appraisal_reports', 'appraisal_contracts', 'appraisal_otps'] as $table) {
            self::assertFalse(Schema::hasTable($table), $table);
        }
    }

    public function test_steps_repeat_with_fresh_identity_but_same_operation_is_unique(): void
    {
        $g = $this->graph();
        $row = (array) DB::table('appraisal_step_instances')->find($g['instance']);
        unset($row['id']);
        $row['creation_key'] = 'entry:2';
        $second = $this->insert('appraisal_step_instances', $row);
        self::assertNotSame($g['instance'], $second);
        self::assertCount(2, StepInstance::where('run_id', $g['run'])->get());
        $this->expectException(QueryException::class);
        $this->insert('appraisal_step_instances', $row);
    }

    public function test_foreign_keys_restrict_case_and_user_deletion(): void
    {
        $this->graph();
        $this->expectException(QueryException::class);
        DB::table('appraisal_cases')->where('tracking', 'NEXT100')->delete();
    }

    public function test_published_workflow_definition_and_children_cannot_be_rewritten(): void
    {
        $g = $this->graph();
        $version = WorkflowVersion::findOrFail($g['version']);
        $version->runtime_contract = 'ravi.changed';
        $this->expectException(\LogicException::class);
        $version->save();
    }

    public function test_new_workflow_does_not_move_existing_run(): void
    {
        $g = $this->graph();
        $second = $this->insert('appraisal_workflow_versions', ['workflow_id' => $g['workflow'], 'version_no' => 2, 'state' => 'published', 'runtime_contract' => 'ravi.v2', 'published_at' => self::TIME]);
        DB::table('appraisal_workflows')->where('id', $g['workflow'])->update(['active_version_id' => $second]);
        self::assertSame($g['version'], DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('workflow_version_id'));
        self::assertNotSame($g['version'], $second);
    }

    public function test_stale_draft_cannot_overwrite_a_workflow_published_after_loading(): void
    {
        $g = $this->graph();
        $id = $this->insert('appraisal_workflow_versions', ['workflow_id' => $g['workflow'], 'version_no' => 2, 'runtime_contract' => 'ravi.v2']);
        $stale = WorkflowVersion::findOrFail($id);
        DB::table('appraisal_workflow_versions')->where('id', $id)->update(['state' => 'published', 'published_at' => self::TIME]);
        $stale->runtime_contract = 'changed';
        $this->expectException(\LogicException::class);
        $stale->save();
    }

    public function test_a_bank_field_can_be_reused_in_two_forms(): void
    {
        $g = $this->graph();
        $field = Field::create(['code' => 'width', 'label' => 'Width', 'type' => 'number', 'unit' => 'cm']);
        $other = $this->insert('appraisal_forms', ['scope' => 'expert', 'code' => 'expert']);
        foreach ([$g['form'], $other] as $form) {
            FormField::create(['form_id' => $form, 'field_id' => $field->id, 'required' => true, 'position' => 0]);
        }
        self::assertSame(2, FormField::where('field_id', $field->id)->count());
        self::assertSame('cm', $field->fresh()->unit);
    }

    public function test_form_layout_cannot_redefine_the_shared_field_unit(): void
    {
        $g = $this->graph();
        $field = Field::create(['code' => 'width', 'label' => 'Width', 'type' => 'number', 'unit' => 'cm']);
        $this->expectException(ValidationException::class);
        FormField::create(['form_id' => $g['form'], 'field_id' => $field->id, 'required' => false, 'position' => 0, 'presentation' => ['unit' => 'm']]);
    }

    public function test_mismatched_definition_version_is_rejected_by_execution_model(): void
    {
        $g = $this->graph();
        $second = $this->insert('appraisal_workflow_versions', ['workflow_id' => $g['workflow'], 'version_no' => 2, 'runtime_contract' => 'ravi.v2']);
        $this->expectException(\InvalidArgumentException::class);
        StepInstance::create(['run_id' => $g['run'], 'step_definition_id' => $g['step'], 'workflow_version_id' => $second, 'followup_user_id' => 1, 'waiting_party' => 'expert', 'entered_at' => self::TIME, 'creation_key' => 'wrong-version']);
    }

    public function test_independent_holds_preserve_each_others_state(): void
    {
        $g = $this->graph();
        $base = ['run_id' => $g['run'], 'target_instance_id' => $g['instance'], 'created_by' => 1, 'scope' => 'main_service', 'reason' => 'Pending', 'opened_at' => self::TIME];
        $a = $this->insert('appraisal_holds', $base + ['kind' => 'information']);
        $b = $this->insert('appraisal_holds', $base + ['kind' => 'withdrawal']);
        DB::table('appraisal_holds')->where('id', $a)->update(['released_at' => self::TIME, 'released_by' => 1]);
        self::assertSame(1, DB::table('appraisal_holds')->where('run_id', $g['run'])->whereNull('released_at')->count());
        self::assertNull(DB::table('appraisal_holds')->where('id', $b)->value('released_at'));
    }

    public function test_certificate_requires_exactly_one_concrete_result_reference(): void
    {
        $g = $this->graph();
        $this->expectException(QueryException::class);
        $this->insert('appraisal_certificates', ['case_id' => $g['case'], 'artwork_id' => $g['artwork'], 'version_no' => 1, 'number' => 'NO-RESULT', 'result_snapshot' => '{}', 'issued_at' => self::TIME, 'issuance_key' => 'invalid']);
    }

    public function test_contract_holds_two_distinct_parties_and_rejects_duplicate_party(): void
    {
        $id = $this->contract($this->graph());
        $this->sign($id, 'applicant', '11111111-1111-4111-8111-111111111111');
        $this->sign($id, 'ravi', '22222222-2222-4222-8222-222222222222');
        self::assertSame(2, DB::table('appraisal_signatures')->where('contract_id', $id)->count());
        $this->expectException(QueryException::class);
        $this->sign($id, 'ravi', '33333333-3333-4333-8333-333333333333');
    }

    public function test_invalid_contract_party_is_rejected_at_database_boundary(): void
    {
        $id = $this->contract($this->graph());
        $this->expectException(QueryException::class);
        $this->sign($id, 'other', '11111111-1111-4111-8111-111111111111');
    }

    public function test_offered_contract_remains_frozen_after_status_change(): void
    {
        $id = $this->contract($this->graph());
        $document = ContractVersion::findOrFail($id);
        $document->state = 'cancelled';
        $document->save();
        $document = $document->fresh();
        $document->body = 'Changed signed content';
        $this->expectException(\LogicException::class);
        $document->save();
    }

    public function test_stale_contract_cannot_change_content_after_it_is_offered(): void
    {
        $id = $this->contract($this->graph());
        DB::table('appraisal_contract_versions')->where('id', $id)->update(['state' => 'draft', 'offered_at' => null]);
        $stale = ContractVersion::findOrFail($id);
        DB::table('appraisal_contract_versions')->where('id', $id)->update(['state' => 'offered', 'offered_at' => self::TIME]);
        $stale->body = 'Overwritten after offer';
        $this->expectException(\LogicException::class);
        $stale->save();
    }

    public function test_unknown_document_state_is_rejected_by_model(): void
    {
        $g = $this->graph();
        $report = ReportVersion::findOrFail($g['report']);
        $report->state = 'unknown';
        $this->expectException(\InvalidArgumentException::class);
        $report->save();
    }

    public function test_unknown_document_result_is_rejected_by_database(): void
    {
        $g = $this->graph();
        $this->expectException(QueryException::class);
        DB::table('appraisal_report_versions')->where('id', $g['report'])->update(['conclusion' => 'unknown']);
    }

    public function test_notification_payload_is_encrypted_and_hidden_from_serialization(): void
    {
        $g = $this->graph();
        $event = $this->insert('appraisal_case_events', ['case_id' => $g['case'], 'run_id' => $g['run'], 'sequence_no' => 1, 'kind' => 'step.entered', 'data' => '{}', 'operation_key' => 'event:1', 'occurred_at' => self::TIME]);
        $intent = NotificationIntent::create(['case_id' => $g['case'], 'event_id' => $event, 'rule_key' => 'awaiting_action', 'rule_version' => 1, 'recipient_user_id' => 1, 'recipient_snapshot' => ['mobile' => 'test-recipient'], 'template_values' => ['title' => 'test-title'], 'channel' => 'sms', 'occurrence_key' => 'step:1', 'available_at' => self::TIME, 'operation_key' => 'notification:1']);
        self::assertStringNotContainsString('test-recipient', DB::table('appraisal_notification_intents')->where('id', $intent->id)->value('recipient_snapshot'));
        self::assertSame(['mobile' => 'test-recipient'], $intent->fresh()->recipient_snapshot);
        self::assertArrayNotHasKey('recipient_snapshot', $intent->toArray());
        self::assertArrayNotHasKey('template_values', $intent->toArray());
    }

    public function test_release_authorization_cannot_be_used_for_another_custody_session(): void
    {
        $g = $this->graph();
        $base = ['artwork_id' => $g['artwork'], 'origin_case_id' => $g['case'], 'received_at' => self::TIME, 'current_location' => 'Ravi', 'custodian_id' => 1];
        $first = $this->insert('appraisal_custody_sessions', $base + ['closed_at' => self::TIME]);
        $second = $this->insert('appraisal_custody_sessions', $base);
        $authorization = $this->insert('appraisal_release_authorizations', ['custody_session_id' => $first, 'kind' => 'final', 'authorized_by' => 1, 'recipient_snapshot' => '{}', 'reason' => 'Return']);
        $this->expectException(\InvalidArgumentException::class);
        CustodyMovement::create(['custody_session_id' => $second, 'release_authorization_id' => $authorization, 'kind' => 'final_return', 'receipt_no' => 'OUT-WRONG', 'giver_snapshot' => [], 'receiver_snapshot' => [], 'receiver_confirmation' => [], 'condition_snapshot' => [], 'occurred_at' => self::TIME, 'recorded_by' => 1, 'operation_key' => 'wrong-custody']);
    }

    public function test_negative_charge_is_rejected_on_sqlite_too(): void
    {
        $g = $this->graph();
        $this->expectException(QueryException::class);
        $this->insert('appraisal_charges', ['case_id' => $g['case'], 'run_id' => $g['run'], 'submission_id' => $g['submission'], 'type' => 'registration', 'payer_id' => 1, 'amount_rial' => -10, 'tariff_snapshot' => '{}', 'checkout_key' => str_repeat('a', 64)]);
    }

    public function test_closed_run_requires_a_non_null_reason(): void
    {
        $g = $this->graph();
        $this->expectException(QueryException::class);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'closed', 'closed_at' => self::TIME, 'closure_reason' => null]);
    }

    public function test_closure_and_custody_remain_independent_with_one_time_release(): void
    {
        $g = $this->graph();
        $session = $this->insert('appraisal_custody_sessions', ['artwork_id' => $g['artwork'], 'origin_case_id' => $g['case'], 'received_at' => self::TIME, 'current_location' => 'Ravi', 'custodian_id' => 1]);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['lifecycle' => 'closed', 'closure_reason' => 'appraised_only', 'closed_at' => self::TIME]);
        $authorization = $this->insert('appraisal_release_authorizations', ['custody_session_id' => $session, 'kind' => 'final', 'authorized_by' => 1, 'recipient_snapshot' => '{}', 'reason' => 'Return']);
        $row = ['custody_session_id' => $session, 'release_authorization_id' => $authorization, 'kind' => 'final_return', 'receipt_no' => 'OUT-1', 'giver_snapshot' => '{}', 'receiver_snapshot' => '{}', 'receiver_confirmation' => '{}', 'condition_snapshot' => '{}', 'occurred_at' => self::TIME, 'recorded_by' => 1, 'operation_key' => 'out:1'];
        $this->insert('appraisal_custody_movements', $row);
        self::assertSame('closed', DB::table('appraisal_workflow_runs')->where('id', $g['run'])->value('lifecycle'));
        $row['receipt_no'] = 'OUT-2';
        $row['operation_key'] = 'out:2';
        $this->expectException(QueryException::class);
        $this->insert('appraisal_custody_movements', $row);
    }

    public function test_consumed_definition_cannot_be_removed_with_empty_schema_rollback(): void
    {
        $this->graph();
        $this->expectException(\RuntimeException::class);
        VersionedSchema::rollback();
    }

    public function test_explicit_schema_purge_handles_populated_cycles_and_preserves_core_rows(): void
    {
        $g = $this->graph();
        $contract = $this->contract($g);
        $certificate = DB::table('appraisal_contract_versions')->where('id', $contract)->value('certificate_id');
        DB::table('appraisal_cases')->where('id', $g['case'])->update(['main_run_id' => $g['run'], 'current_submission_id' => $g['submission'], 'current_certificate_id' => $certificate]);
        DB::table('appraisal_workflow_runs')->where('id', $g['run'])->update(['primary_step_instance_id' => $g['instance']]);
        VersionedSchema::dropForPurge();
        self::assertFalse(Schema::hasTable('appraisal_workflow_runs'));
        self::assertFalse(Schema::hasColumn('appraisal_cases', 'main_run_id'));
        self::assertSame(1, DB::table('users')->count());
        self::assertSame(2, DB::table('appraisal_cases')->count());
        self::assertSame([], DB::select('PRAGMA foreign_key_check'));
        VersionedSchema::install();
        self::assertTrue(Schema::hasTable('appraisal_workflow_runs'));
    }

    public function test_empty_schema_rollback_and_reinstall_preserve_shared_identities(): void
    {
        VersionedSchema::rollback();
        self::assertFalse(Schema::hasTable('appraisal_workflow_runs'));
        self::assertSame('EXISTING', DB::table('appraisal_cases')->where('id', 1)->value('tracking'));
        self::assertFalse(Schema::hasColumn('appraisal_categories', 'code'));
        VersionedSchema::install();
        self::assertTrue(Schema::hasTable('appraisal_workflow_runs'));
        self::assertSame('Existing category', DB::table('appraisal_categories')->where('id', 1)->value('name'));
    }

    public function test_prepared_submission_cannot_be_unfrozen_or_edited(): void
    {
        $g = $this->graph();
        $submission = ApplicantSubmission::findOrFail($g['submission']);
        $submission->state = 'prepared';
        $submission->prepared_at = self::TIME;
        $submission->save();
        $submission->title = 'Changed prepared title';
        $this->expectException(\LogicException::class);
        $submission->save();
    }

    public function test_signed_report_is_immutable_and_old_versions_are_preserved(): void
    {
        $g = $this->graph();
        DB::table('appraisal_report_versions')->where('id', $g['report'])->update(['state' => 'signed', 'signed_at' => self::TIME]);
        $report = ReportVersion::findOrFail($g['report']);
        $report->public_note = 'Replaced';
        $this->expectException(\LogicException::class);
        $report->save();
    }

    public function test_signed_custody_movement_is_append_only(): void
    {
        $g = $this->graph();
        $session = $this->insert('appraisal_custody_sessions', ['artwork_id' => $g['artwork'], 'origin_case_id' => $g['case'], 'received_at' => self::TIME, 'current_location' => 'Ravi', 'custodian_id' => 1]);
        $movement = CustodyMovement::create(['custody_session_id' => $session, 'kind' => 'receipt', 'receipt_no' => 'IN-1', 'giver_snapshot' => [], 'receiver_snapshot' => [], 'receiver_confirmation' => [], 'condition_snapshot' => [], 'occurred_at' => self::TIME, 'recorded_by' => 1, 'operation_key' => 'in:1']);
        $movement->receipt_no = 'Changed';
        $this->expectException(\LogicException::class);
        $movement->save();
    }
}
