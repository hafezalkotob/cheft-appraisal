<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class DefinitionSchema
{
    public const TABLES = [
        'appraisal_category_experts',
        'appraisal_fields',
        'appraisal_forms',
        'appraisal_form_fields',
        'appraisal_category_forms',
        'appraisal_work_queues',
        'appraisal_workflows',
        'appraisal_workflow_versions',
        'appraisal_workflow_steps',
        'appraisal_workflow_transitions',
    ];

    public const ADDED_COLUMNS = [];

    public static function create(): void
    {
        Schema::create('appraisal_category_experts', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'category_id', 'appraisal_categories');
            Columns::ref($t, 'user_id', 'users');
            $t->boolean('active')->default(true);
            Columns::ref($t, 'added_by', 'users');
            $t->timestamps();
            Columns::unique($t, 'appraisal_category_experts', ['category_id', 'user_id']);
            Columns::index($t, 'appraisal_category_experts', ['user_id', 'active']);
        });

        Schema::create('appraisal_fields', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 100);
            $t->string('label', 200);
            $t->string('type', 30);
            $t->string('unit', 50)->nullable();
            $t->text('description')->nullable();
            $t->json('options')->nullable();
            $t->json('validation')->nullable();
            $t->boolean('active')->default(true);
            $t->softDeletes();
            $t->timestamps();
            Columns::unique($t, 'appraisal_fields', ['code']);
        });

        Schema::create('appraisal_forms', function (Blueprint $t): void {
            $t->id();
            $t->string('scope', 20);
            $t->string('code', 100);
            $t->string('title', 200);
            $t->text('description')->nullable();
            $t->boolean('active')->default(true);
            $t->softDeletes();
            $t->timestamps();
            Columns::unique($t, 'appraisal_forms', ['code']);
        });

        Schema::create('appraisal_form_fields', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'form_id', 'appraisal_forms');
            Columns::ref($t, 'field_id', 'appraisal_fields');
            $t->boolean('required')->default(false);
            $t->unsignedInteger('position')->default(0);
            $t->json('presentation')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_form_fields', ['form_id', 'field_id']);
            Columns::index($t, 'appraisal_form_fields', ['form_id', 'position']);
        });
        Schema::create('appraisal_category_forms', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'category_id', 'appraisal_categories');
            Columns::ref($t, 'form_id', 'appraisal_forms');
            $t->string('scope', 20);
            $t->timestamps();
            Columns::unique($t, 'appraisal_category_forms', ['category_id', 'scope']);
            Columns::unique($t, 'appraisal_category_forms', ['category_id', 'form_id']);
        });

        Schema::create('appraisal_work_queues', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 100);
            $t->string('name', 200);
            Columns::ref($t, 'followup_user_id', 'users', true);
            $t->boolean('active')->default(false);
            $t->timestamps();
            Columns::unique($t, 'appraisal_work_queues', ['code']);
        });

        Schema::create('appraisal_workflows', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 100);
            $t->string('name', 200);
            Columns::ref($t, 'active_version_id', 'appraisal_workflow_versions', true);
            $t->timestamps();
            Columns::unique($t, 'appraisal_workflows', ['code']);
        });

        Schema::create('appraisal_workflow_versions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'workflow_id', 'appraisal_workflows');
            $t->unsignedInteger('version_no');
            $t->string('state', 20)->default('draft');
            $t->string('runtime_contract', 100);
            $t->json('policy_snapshot')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_workflow_versions', ['workflow_id', 'version_no']);
        });

        Schema::create('appraisal_workflow_steps', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'workflow_version_id', 'appraisal_workflow_versions');
            $t->string('code', 100);
            $t->string('phase_code', 100);
            $t->string('kind', 20);
            $t->string('scope', 40);
            $t->string('handler_key', 100);
            $t->unsignedInteger('handler_version')->default(1);
            $t->string('permission_key', 150)->nullable();
            Columns::ref($t, 'default_queue_id', 'appraisal_work_queues', true);
            $t->json('policy')->nullable();
            $t->timestamps();
            Columns::unique($t, 'appraisal_workflow_steps', ['workflow_version_id', 'code']);
            Columns::index($t, 'appraisal_workflow_steps', ['workflow_version_id', 'phase_code']);
        });

        Schema::create('appraisal_workflow_transitions', function (Blueprint $t): void {
            $t->id();
            Columns::ref($t, 'workflow_version_id', 'appraisal_workflow_versions');
            Columns::ref($t, 'from_step_id', 'appraisal_workflow_steps');
            $t->string('action_key', 100);
            Columns::ref($t, 'to_step_id', 'appraisal_workflow_steps', true);
            $t->string('target_kind', 30)->default('step');
            $t->string('guard_key', 100)->nullable();
            $t->string('effect_key', 100)->nullable();
            $t->unsignedInteger('priority')->default(0);
            $t->timestamps();
            Columns::unique($t, 'appraisal_workflow_transitions', ['workflow_version_id', 'from_step_id', 'action_key', 'priority']);
        });
    }
}
