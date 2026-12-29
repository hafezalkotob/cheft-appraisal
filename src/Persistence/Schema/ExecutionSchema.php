<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class ExecutionSchema
{
    public const TABLES = [
        'appraisal_workflow_runs', 'appraisal_applicant_submissions', 'appraisal_step_instances',
        'appraisal_review_missions', 'appraisal_holds', 'appraisal_action_requests',
        'appraisal_decisions', 'appraisal_case_events', 'appraisal_information_requests', 'appraisal_followups',
    ];

    public const ADDED_COLUMNS = [
        'appraisal_cases' => ['artwork_id', 'applicant_form_id', 'expert_form_id', 'initial_workflow_version_id', 'current_submission_id', 'main_run_id', 'current_certificate_id', 'supervisor_id', 'lock_version'],
        'appraisal_media' => ['uploader_id', 'disk', 'content_digest', 'visibility', 'state'],
    ];

    public static function create(): void
    {
        Schema::table('appraisal_cases', function (Blueprint $t): void {
            foreach ([
                'artwork_id' => 'appraisal_artworks', 'applicant_form_id' => 'appraisal_forms',
                'expert_form_id' => 'appraisal_forms', 'current_submission_id' => 'appraisal_applicant_submissions',
                'initial_workflow_version_id' => 'appraisal_workflow_versions',
                'main_run_id' => 'appraisal_workflow_runs', 'current_certificate_id' => 'appraisal_certificates', 'supervisor_id' => 'users',
            ] as $column => $target) {
                Columns::ref($t, $column, $target, true);
            }
            $t->unsignedInteger('lock_version')->default(0);
        });
        Schema::table('appraisal_media', function (Blueprint $t): void {
            Columns::ref($t, 'uploader_id', 'users', true);
            $t->string('disk', 80)->nullable();
            $t->string('content_digest', 64)->nullable();
            $t->string('visibility', 30)->default('private');
            $t->string('state', 30)->default('stored');
        });
        Schema::create('appraisal_workflow_runs', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'service_request_id', 'appraisal_service_requests', true);
            Columns::ref($t, 'workflow_version_id', 'appraisal_workflow_versions');
            Columns::ref($t, 'primary_step_instance_id', 'appraisal_step_instances', true);
            $t->string('kind', 30)->default('main');
            $t->string('lifecycle', 20)->default('draft');
            $t->string('closure_reason', 40)->nullable();
            $t->string('creation_key', 100);
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            Columns::unique($t, 'appraisal_workflow_runs', ['creation_key']);
            Columns::unique($t, 'appraisal_workflow_runs', ['service_request_id']);
            Columns::index($t, 'appraisal_workflow_runs', ['case_id', 'lifecycle']);
        });
        Schema::create('appraisal_applicant_submissions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'form_id', 'appraisal_forms');
            $t->unsignedInteger('version_no');
            $t->string('title', 255);
            $t->string('capacity', 30)->default('owner');
            $t->boolean('declared_price_known');
            $t->unsignedBigInteger('declared_value_rial')->nullable();
            $t->string('state', 20)->default('draft');
            $t->timestamp('prepared_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_applicant_submissions', ['case_id', 'version_no']);
        });
        Schema::create('appraisal_step_instances', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            Columns::ref($t, 'step_definition_id', 'appraisal_workflow_steps');
            Columns::ref($t, 'workflow_version_id', 'appraisal_workflow_versions');
            Columns::ref($t, 'origin_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'parent_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'mission_id', 'appraisal_review_missions', true);
            Columns::ref($t, 'queue_id', 'appraisal_work_queues', true);
            Columns::ref($t, 'assigned_to', 'users', true);
            Columns::ref($t, 'followup_user_id', 'users');
            $t->string('waiting_party', 40);
            $t->string('state', 20)->default('ready');
            $t->timestamp('entered_at');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamp('due_at')->nullable();
            $t->string('creation_key', 100);
            $t->json('result')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            Columns::unique($t, 'appraisal_step_instances', ['creation_key']);
            foreach ([['assigned_to', 'state', 'entered_at'], ['queue_id', 'state', 'entered_at'], ['followup_user_id', 'state', 'due_at'], ['run_id', 'state'], ['step_definition_id', 'state', 'entered_at']] as $columns) {
                Columns::index($t, 'appraisal_step_instances', $columns);
            }
        });
        Schema::create('appraisal_review_missions', function (Blueprint $t): void {
            $t->id();
            foreach (['case_id' => 'appraisal_cases', 'run_id' => 'appraisal_workflow_runs', 'category_id' => 'appraisal_categories', 'form_id' => 'appraisal_forms', 'expert_id' => 'users', 'assigned_by' => 'users'] as $column => $target) {
                Columns::ref($t, $column, $target);
            }
            Columns::ref($t, 'source_mission_id', 'appraisal_review_missions', true);
            Columns::ref($t, 'submission_id', 'appraisal_applicant_submissions', true);
            Columns::ref($t, 'source_decision_id', 'appraisal_decisions', true);
            $t->string('type', 30)->default('technical');
            $t->unsignedInteger('sequence_no');
            $t->text('reason');
            $t->string('state', 20)->default('assigned');
            $t->timestamp('assigned_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_review_missions', ['case_id', 'sequence_no']);
        });
        Schema::create('appraisal_holds', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            Columns::ref($t, 'target_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'origin_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'source_request_id', 'appraisal_action_requests', true);
            Columns::ref($t, 'created_by', 'users');
            Columns::ref($t, 'released_by', 'users', true);
            $t->string('kind', 40);
            $t->string('scope', 40);
            $t->text('reason');
            $t->timestamp('opened_at');
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
            Columns::index($t, 'appraisal_holds', ['run_id', 'released_at']);
            Columns::index($t, 'appraisal_holds', ['target_instance_id', 'released_at']);
        });
        Schema::create('appraisal_action_requests', function (Blueprint $t): void {
            $t->id();
            foreach (['case_id' => 'appraisal_cases', 'run_id' => 'appraisal_workflow_runs', 'origin_instance_id' => 'appraisal_step_instances', 'requested_by' => 'users'] as $column => $target) {
                Columns::ref($t, $column, $target);
            }
            foreach (['source_report_id' => 'appraisal_report_versions', 'source_decision_id' => 'appraisal_decisions', 'source_certificate_id' => 'appraisal_certificates', 'resolved_decision_id' => 'appraisal_decisions'] as $column => $target) {
                Columns::ref($t, $column, $target, true);
            }
            $t->string('type', 40);
            $t->text('reason');
            $t->string('state', 20)->default('open');
            $t->string('request_key', 100);
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_action_requests', ['request_key']);
        });
        Schema::create('appraisal_decisions', function (Blueprint $t): void {
            $t->id();
            foreach (['case_id' => 'appraisal_cases', 'run_id' => 'appraisal_workflow_runs', 'step_instance_id' => 'appraisal_step_instances', 'actor_id' => 'users'] as $column => $target) {
                Columns::ref($t, $column, $target);
            }
            foreach (['action_request_id' => 'appraisal_action_requests', 'source_report_id' => 'appraisal_report_versions', 'source_minutes_id' => 'appraisal_commission_minutes'] as $column => $target) {
                Columns::ref($t, $column, $target, true);
            }
            $t->string('type', 40);
            $t->text('reason');
            $t->json('context')->nullable();
            $t->timestamp('decided_at');
            $t->string('operation_key', 100);
            $t->timestamps();
            Columns::unique($t, 'appraisal_decisions', ['operation_key']);
        });
        Schema::create('appraisal_case_events', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs', true);
            Columns::ref($t, 'step_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'actor_id', 'users', true);
            $t->unsignedInteger('sequence_no');
            $t->string('kind', 60);
            $t->json('data');
            $t->string('operation_key', 100);
            $t->timestamp('occurred_at');
            $t->timestamps();
            Columns::unique($t, 'appraisal_case_events', ['case_id', 'sequence_no']);
            Columns::unique($t, 'appraisal_case_events', ['operation_key']);
        });
        Schema::create('appraisal_information_requests', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            Columns::ref($t, 'origin_instance_id', 'appraisal_step_instances');
            Columns::ref($t, 'mission_id', 'appraisal_review_missions', true);
            Columns::ref($t, 'ticket_id', 'tickets');
            Columns::ref($t, 'requested_by', 'users');
            Columns::ref($t, 'hold_id', 'appraisal_holds');
            Columns::ref($t, 'last_reviewed_message_id', 'ticket_messages', true);
            $t->string('state', 30)->default('awaiting_customer');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_information_requests', ['ticket_id']);
            Columns::unique($t, 'appraisal_information_requests', ['hold_id']);
        });
        Schema::create('appraisal_followups', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs', true);
            Columns::ref($t, 'step_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'actor_id', 'users');
            $t->string('method', 30);
            $t->text('summary');
            $t->string('visibility', 30)->default('internal');
            $t->string('external_reference', 150)->nullable();
            $t->timestamp('occurred_at');
            $t->timestamps();
        });
    }
}
