<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('appraisal_applicants', function (Blueprint $t) {
            $t->id(); $t->string('mobile', 20)->unique();
            $t->string('first_name', 100)->nullable(); $t->string('last_name', 100)->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable(); $t->timestamps();
        });
        Schema::create('appraisal_cases', function (Blueprint $t) {
            $t->id(); $t->foreignId('applicant_id')->constrained('appraisal_applicants')->restrictOnDelete();
            $t->string('tracking', 32)->unique(); $t->string('status', 30)->default('draft')->index();
            $t->string('capacity', 20)->default('owner');
            $t->json('declared'); $t->json('review')->nullable();
            $t->foreignId('expert_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('revision')->default(0);
            $t->string('decision', 20)->nullable(); $t->text('public_note')->nullable(); $t->text('internal_note')->nullable();
            $t->text('information_note')->nullable(); $t->timestamp('submitted_at')->nullable();
            $t->timestamp('finalized_at')->nullable(); $t->timestamps();
        });
        Schema::create('appraisal_media', function (Blueprint $t) {
            $t->id(); $t->foreignId('case_id')->constrained('appraisal_cases')->restrictOnDelete();
            $t->string('path'); $t->string('thumbnail')->nullable(); $t->string('mime', 50);
            $t->string('name'); $t->unsignedBigInteger('bytes'); $t->unsignedInteger('position')->default(0);
            $t->boolean('is_primary')->default(false); $t->timestamps();
        });
        Schema::create('appraisal_reports', function (Blueprint $t) {
            $t->id(); $t->foreignId('case_id')->constrained('appraisal_cases')->restrictOnDelete();
            $t->foreignId('expert_id')->constrained('users')->restrictOnDelete();
            $t->unsignedInteger('revision'); $t->json('fields'); $t->string('decision', 20);
            $t->text('public_note'); $t->text('internal_note')->nullable();
            $t->string('digest', 64); $t->string('ip', 45)->nullable();
            $t->timestamp('signed_at'); $t->timestamps(); $t->unique(['case_id', 'revision']);
        });
        Schema::create('appraisal_otps', function (Blueprint $t) {
            $t->uuid('id')->primary(); $t->string('purpose', 20); $t->string('mobile', 20)->index();
            $t->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $t->foreignId('case_id')->nullable()->constrained('appraisal_cases')->cascadeOnDelete();
            $t->string('digest', 64)->nullable(); $t->string('code_hash'); $t->string('session_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0); $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable(); $t->timestamps();
        });
        Schema::create('appraisal_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('case_id')->constrained('appraisal_cases')->restrictOnDelete();
            $t->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action', 50); $t->json('details')->nullable(); $t->timestamp('created_at');
        });
        Schema::create('appraisal_responses', function (Blueprint $t) {
            $t->id(); $t->foreignId('case_id')->constrained('appraisal_cases')->restrictOnDelete();
            $t->foreignId('report_id')->constrained('appraisal_reports')->restrictOnDelete();
            $t->foreignId('applicant_id')->constrained('appraisal_applicants')->restrictOnDelete();
            $t->string('choice', 20); $t->text('comment')->nullable(); $t->timestamps();
            $t->unique(['report_id', 'applicant_id']);
        });
        Schema::create('appraisal_assets', function (Blueprint $t) {
            $t->id(); $t->string('number', 64)->unique();
            $t->foreignId('case_id')->unique()->constrained('appraisal_cases')->restrictOnDelete();
            $t->foreignId('report_id')->constrained('appraisal_reports')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->json('snapshot'); $t->json('media_snapshot'); $t->string('location')->nullable();
            $t->text('note')->nullable(); $t->timestamp('entered_at'); $t->timestamps();
        });
        Schema::create('appraisal_messages', function (Blueprint $t) {
            $t->id(); $t->string('event', 30); $t->string('mobile', 20);
            $t->foreignId('case_id')->nullable()->constrained('appraisal_cases')->nullOnDelete();
            $t->text('payload'); $t->string('status', 20)->default('pending')->index();
            $t->unsignedInteger('attempts')->default(0); $t->timestamp('sent_at')->nullable();
            $t->timestamp('available_at'); $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['messages', 'assets', 'responses', 'events', 'otps', 'reports', 'media', 'cases', 'applicants'] as $table) {
            Schema::dropIfExists('appraisal_'.$table);
        }
    }
};
