<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class DocumentSchema
{
    public const TABLES = [
        'appraisal_report_versions', 'appraisal_commissions', 'appraisal_commission_members',
        'appraisal_commission_minutes', 'appraisal_certificates', 'appraisal_contract_versions',
        'appraisal_signature_challenges', 'appraisal_signatures', 'appraisal_visits',
        'appraisal_visit_quotes', 'appraisal_charges', 'appraisal_charge_orders',
        'appraisal_notification_intents',
    ];

    public const ADDED_COLUMNS = [];

    public static function create(): void
    {
        Schema::create('appraisal_report_versions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'mission_id', 'appraisal_review_missions');
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            Columns::ref($t, 'form_id', 'appraisal_forms');
            Columns::ref($t, 'author_id', 'users');
            $t->unsignedInteger('version_no');
            $t->string('conclusion', 40)->nullable();
            $t->string('authenticity_result', 40)->nullable();
            $t->unsignedBigInteger('valuation_rial')->nullable();
            $t->text('public_note')->nullable();
            $t->text('internal_note')->nullable();
            $t->char('content_digest', 64)->nullable();
            $t->string('state', 30)->default('draft');
            $t->timestamp('signed_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_report_versions', ['mission_id', 'version_no']);
            Columns::index($t, 'appraisal_report_versions', ['case_id', 'state']);
        });

        Schema::create('appraisal_commissions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            $t->unsignedInteger('sequence_no');
            Columns::ref($t, 'created_by', 'users');
            Columns::ref($t, 'chair_id', 'users', true);
            $t->text('reason');
            $t->string('state', 30)->default('draft');
            Columns::ref($t, 'source_decision_id', 'appraisal_decisions');
            $t->timestamps();
            Columns::unique($t, 'appraisal_commissions', ['case_id', 'sequence_no']);
        });

        Schema::create('appraisal_commission_members', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'commission_id', 'appraisal_commissions');
            Columns::ref($t, 'user_id', 'users');
            Columns::ref($t, 'source_report_id', 'appraisal_report_versions', true);
            $t->string('opinion', 40)->nullable();
            $t->text('note')->nullable();
            Columns::ref($t, 'recorded_by', 'users', true);
            $t->timestamps();
            Columns::unique($t, 'appraisal_commission_members', ['commission_id', 'user_id']);
        });

        Schema::create('appraisal_commission_minutes', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'commission_id', 'appraisal_commissions');
            $t->unsignedInteger('version_no');
            $t->longText('body');
            $t->string('conclusion', 40)->nullable();
            $t->string('authenticity_result', 40)->nullable();
            $t->unsignedBigInteger('valuation_rial')->nullable();
            $t->longText('member_snapshot');
            $t->char('content_digest', 64)->nullable();
            $t->string('state', 30)->default('draft');
            $t->timestamp('signed_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_commission_minutes', ['commission_id', 'version_no']);
        });

        Schema::create('appraisal_certificates', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'artwork_id', 'appraisal_artworks');
            $t->unsignedInteger('version_no');
            $t->string('number', 100);
            Columns::ref($t, 'report_id', 'appraisal_report_versions', true);
            Columns::ref($t, 'minutes_id', 'appraisal_commission_minutes', true);
            $t->longText('result_snapshot');
            $t->unsignedBigInteger('valuation_rial')->nullable();
            $t->string('status', 30)->default('issued');
            Columns::ref($t, 'replaces_id', 'appraisal_certificates', true);
            $t->timestamp('issued_at');
            $t->string('issuance_key', 150);
            $t->timestamps();
            Columns::unique($t, 'appraisal_certificates', ['case_id', 'version_no']);
            Columns::unique($t, 'appraisal_certificates', ['number']);
            Columns::unique($t, 'appraisal_certificates', ['issuance_key']);
        });
        Columns::oneOf('appraisal_certificates', ['report_id', 'minutes_id']);

        Schema::create('appraisal_contract_versions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            Columns::ref($t, 'service_request_id', 'appraisal_service_requests');
            Columns::ref($t, 'certificate_id', 'appraisal_certificates');
            $t->unsignedInteger('version_no');
            Columns::ref($t, 'previous_version_id', 'appraisal_contract_versions', true);
            Columns::ref($t, 'negotiation_ticket_id', 'tickets', true);
            $t->longText('body');
            $t->longText('terms_snapshot');
            $t->char('content_digest', 64)->nullable();
            $t->string('state', 30)->default('draft');
            Columns::ref($t, 'created_by', 'users');
            $t->timestamp('offered_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_contract_versions', ['service_request_id', 'version_no']);
            Columns::index($t, 'appraisal_contract_versions', ['case_id', 'state']);
        });

        Schema::create('appraisal_signature_challenges', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            Columns::ref($t, 'user_id', 'users');
            $t->string('purpose', 80);
            Columns::ref($t, 'report_id', 'appraisal_report_versions', true);
            Columns::ref($t, 'minutes_id', 'appraisal_commission_minutes', true);
            Columns::ref($t, 'contract_id', 'appraisal_contract_versions', true);
            $t->string('party', 30);
            $t->char('content_digest', 64);
            $t->string('code_hash', 255);
            $t->char('session_hash', 64);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            Columns::index($t, 'appraisal_signature_challenges', ['user_id', 'expires_at']);
        });
        Columns::oneOf('appraisal_signature_challenges', ['report_id', 'minutes_id', 'contract_id']);

        Schema::create('appraisal_signatures', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'report_id', 'appraisal_report_versions', true);
            Columns::ref($t, 'minutes_id', 'appraisal_commission_minutes', true);
            Columns::ref($t, 'contract_id', 'appraisal_contract_versions', true);
            $t->string('party', 30);
            Columns::ref($t, 'user_id', 'users');
            $t->longText('capacity_snapshot');
            $t->char('content_digest', 64);
            Columns::uuidRef($t, 'challenge_id', 'appraisal_signature_challenges');
            $t->timestamp('signed_at');
            $t->longText('evidence');
            $t->timestamps();
            Columns::unique($t, 'appraisal_signatures', ['report_id']);
            Columns::unique($t, 'appraisal_signatures', ['minutes_id']);
            Columns::unique($t, 'appraisal_signatures', ['contract_id', 'party']);
            Columns::unique($t, 'appraisal_signatures', ['challenge_id']);
        });
        Columns::oneOf('appraisal_signatures', ['report_id', 'minutes_id', 'contract_id']);

        Schema::create('appraisal_visits', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'mission_id', 'appraisal_review_missions');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs');
            $t->unsignedInteger('sequence_no');
            $t->string('method', 40);
            $t->string('state', 30)->default('requested');
            Columns::ref($t, 'coordinator_id', 'users', true);
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('performed_at')->nullable();
            Columns::ref($t, 'custody_session_id', 'appraisal_custody_sessions', true);
            $t->text('evidence_note')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_visits', ['mission_id', 'sequence_no']);
            Columns::index($t, 'appraisal_visits', ['state', 'scheduled_at']);
        });

        Schema::create('appraisal_visit_quotes', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'visit_id', 'appraisal_visits');
            $t->unsignedInteger('version_no');
            $t->unsignedBigInteger('base_rial');
            $t->json('adjustments');
            $t->unsignedBigInteger('total_rial');
            $t->string('billing_kind', 30);
            $t->longText('terms');
            Columns::ref($t, 'created_by', 'users');
            Columns::ref($t, 'accepted_by', 'users', true);
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_visit_quotes', ['visit_id', 'version_no']);
        });

        Schema::create('appraisal_charges', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            // Initial appraisal charges precede the submitted main execution.
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs', true);
            Columns::ref($t, 'source_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'submission_id', 'appraisal_applicant_submissions', true);
            Columns::ref($t, 'visit_quote_id', 'appraisal_visit_quotes', true);
            $t->string('type', 40);
            Columns::ref($t, 'payer_id', 'users');
            $t->unsignedBigInteger('amount_rial');
            $t->json('tariff_snapshot');
            $t->string('state', 30)->default('pending');
            Columns::ref($t, 'settled_order_id', 'payment_orders', true);
            $t->char('checkout_key', 64);
            $t->timestamps();
            Columns::unique($t, 'appraisal_charges', ['checkout_key']);
            Columns::unique($t, 'appraisal_charges', ['settled_order_id']);
            Columns::index($t, 'appraisal_charges', ['case_id', 'state']);
        });
        Columns::oneOf('appraisal_charges', ['submission_id', 'visit_quote_id']);

        Schema::create('appraisal_charge_orders', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'charge_id', 'appraisal_charges');
            Columns::ref($t, 'payment_order_id', 'payment_orders');
            $t->timestamp('linked_at');
            $t->string('reconciliation_state', 30)->default('linked');
            $t->timestamps();
            Columns::unique($t, 'appraisal_charge_orders', ['payment_order_id']);
        });

        Schema::create('appraisal_notification_intents', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'case_id', 'appraisal_cases');
            Columns::ref($t, 'run_id', 'appraisal_workflow_runs', true);
            Columns::ref($t, 'step_instance_id', 'appraisal_step_instances', true);
            Columns::ref($t, 'event_id', 'appraisal_case_events');
            $t->string('rule_key', 100);
            $t->unsignedInteger('rule_version');
            Columns::ref($t, 'recipient_user_id', 'users');
            $t->longText('recipient_snapshot');
            $t->longText('template_values');
            $t->string('channel', 100);
            $t->string('occurrence_key', 150);
            $t->timestamp('available_at');
            $t->string('operation_key', 150);
            Columns::ref($t, 'sms_log_id', 'sms_logs', true);
            $t->string('state', 30)->default('pending');
            $t->timestamps();
            Columns::unique($t, 'appraisal_notification_intents', ['operation_key']);
            Columns::unique($t, 'appraisal_notification_intents', ['sms_log_id']);
            Columns::index($t, 'appraisal_notification_intents', ['state', 'available_at', 'id']);
        });
    }
}
