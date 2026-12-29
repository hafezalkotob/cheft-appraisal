<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class CustodySchema
{
    public const TABLES = [
        'appraisal_artworks',
        'appraisal_service_requests',
        'appraisal_custody_sessions',
        'appraisal_release_authorizations',
        'appraisal_custody_movements',
        'appraisal_custody_discrepancies',
        'appraisal_document_media',
    ];

    public const ADDED_COLUMNS = [];

    public static function create(): void
    {
        Schema::create('appraisal_artworks', static function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id');
            Columns::ref($table, 'category_id', 'appraisal_categories');
            $table->string('display_title', 200);
            Columns::ref($table, 'active_custody_session_id', 'appraisal_custody_sessions', true);
            $table->timestamps();

            Columns::unique($table, 'appraisal_artworks', ['public_id']);
            Columns::unique($table, 'appraisal_artworks', ['active_custody_session_id']);
            Columns::index($table, 'appraisal_artworks', ['category_id']);
        });

        Schema::create('appraisal_service_requests', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'artwork_id', 'appraisal_artworks');
            Columns::ref($table, 'origin_case_id', 'appraisal_cases');
            Columns::ref($table, 'certificate_id', 'appraisal_certificates');
            $table->string('type', 32);
            Columns::ref($table, 'requested_by', 'users');
            Columns::ref($table, 'followup_user_id', 'users');
            $table->string('state', 32)->default('requested');
            Columns::ref($table, 'fulfillment_run_id', 'appraisal_workflow_runs', true);
            $table->string('request_key', 150);
            $table->timestamps();

            Columns::unique($table, 'appraisal_service_requests', ['request_key']);
            Columns::unique($table, 'appraisal_service_requests', ['fulfillment_run_id']);
            Columns::index($table, 'appraisal_service_requests', ['artwork_id', 'type', 'state']);
            Columns::index($table, 'appraisal_service_requests', ['origin_case_id']);
            Columns::index($table, 'appraisal_service_requests', ['followup_user_id', 'state']);
        });

        Schema::create('appraisal_custody_sessions', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'artwork_id', 'appraisal_artworks');
            Columns::ref($table, 'origin_case_id', 'appraisal_cases');
            $table->dateTime('received_at');
            $table->dateTime('closed_at')->nullable();
            $table->string('current_location');
            $table->string('state', 32)->default('held');
            Columns::ref($table, 'custodian_id', 'users');
            $table->timestamps();

            Columns::index($table, 'appraisal_custody_sessions', ['artwork_id', 'closed_at']);
            Columns::index($table, 'appraisal_custody_sessions', ['origin_case_id']);
            Columns::index($table, 'appraisal_custody_sessions', ['state', 'custodian_id']);
        });

        Schema::create('appraisal_release_authorizations', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'custody_session_id', 'appraisal_custody_sessions');
            $table->string('kind', 32);
            Columns::ref($table, 'authorized_by', 'users');
            Columns::ref($table, 'recipient_user_id', 'users', true);
            $table->json('recipient_snapshot');
            $table->text('reason');
            $table->dateTime('valid_until')->nullable();
            $table->string('state', 32)->default('active');
            $table->dateTime('used_at')->nullable();
            $table->timestamps();

            Columns::index($table, 'appraisal_release_authorizations', ['custody_session_id', 'state']);
        });

        Schema::create('appraisal_custody_movements', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'custody_session_id', 'appraisal_custody_sessions');
            Columns::ref($table, 'release_authorization_id', 'appraisal_release_authorizations', true);
            Columns::ref($table, 'related_movement_id', 'appraisal_custody_movements', true);
            $table->string('kind', 32);
            $table->string('receipt_no', 64);
            $table->string('from_location')->nullable();
            $table->string('to_location')->nullable();
            $table->json('giver_snapshot');
            $table->json('receiver_snapshot');
            $table->json('receiver_confirmation');
            $table->json('condition_snapshot');
            $table->dateTime('occurred_at');
            Columns::ref($table, 'recorded_by', 'users');
            $table->string('operation_key', 150);
            $table->timestamps();

            Columns::unique($table, 'appraisal_custody_movements', ['receipt_no']);
            Columns::unique($table, 'appraisal_custody_movements', ['operation_key']);
            Columns::unique($table, 'appraisal_custody_movements', ['release_authorization_id']);
            Columns::index($table, 'appraisal_custody_movements', ['custody_session_id', 'occurred_at', 'id']);
            Columns::index($table, 'appraisal_custody_movements', ['related_movement_id']);
        });

        Schema::create('appraisal_custody_discrepancies', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'custody_session_id', 'appraisal_custody_sessions');
            Columns::ref($table, 'movement_id', 'appraisal_custody_movements', true);
            Columns::ref($table, 'opened_by', 'users');
            Columns::ref($table, 'assigned_to', 'users');
            $table->text('description');
            $table->string('state', 32)->default('open');
            $table->text('resolution')->nullable();
            Columns::ref($table, 'resolved_by', 'users', true);
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            Columns::index($table, 'appraisal_custody_discrepancies', ['custody_session_id', 'state']);
            Columns::index($table, 'appraisal_custody_discrepancies', ['movement_id']);
            Columns::index($table, 'appraisal_custody_discrepancies', ['assigned_to', 'state']);
        });

        Schema::create('appraisal_document_media', static function (Blueprint $table): void {
            $table->id();
            Columns::ref($table, 'media_id', 'appraisal_media');
            Columns::ref($table, 'submission_id', 'appraisal_applicant_submissions', true);
            Columns::ref($table, 'report_id', 'appraisal_report_versions', true);
            Columns::ref($table, 'minutes_id', 'appraisal_commission_minutes', true);
            Columns::ref($table, 'contract_id', 'appraisal_contract_versions', true);
            Columns::ref($table, 'custody_movement_id', 'appraisal_custody_movements', true);
            $table->unsignedInteger('position')->default(0);
            $table->string('purpose', 64);
            $table->timestamps();

            foreach (['submission_id', 'report_id', 'minutes_id', 'contract_id', 'custody_movement_id'] as $target) {
                Columns::unique($table, 'appraisal_document_media', ['media_id', $target]);
                Columns::index($table, 'appraisal_document_media', [$target, 'position']);
            }
        });

        Columns::oneOf('appraisal_document_media', [
            'submission_id',
            'report_id',
            'minutes_id',
            'contract_id',
            'custody_movement_id',
        ]);
    }
}
