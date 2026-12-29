<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Shared identities for the single, versioned appraisal workflow. */
final class FoundationSchema
{
    public const TABLES = ['appraisal_media', 'appraisal_cases', 'appraisal_categories', 'appraisal_file_cleanup'];

    public static function install(): void
    {
        Schema::create('appraisal_categories', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 150);
            $t->string('slug', 150)->unique();
            $t->boolean('active')->default(true);
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('appraisal_cases', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('category_id')->constrained('appraisal_categories')->restrictOnDelete();
            $t->string('tracking', 32)->unique();
            $t->timestamp('submitted_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });
        Schema::create('appraisal_media', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('case_id')->constrained('appraisal_cases')->restrictOnDelete();
            $t->string('form_input_key', 100)->nullable();
            $t->string('path');
            $t->string('mime', 50);
            $t->string('name');
            $t->unsignedBigInteger('bytes');
            $t->unsignedInteger('position')->default(0);
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });
        Schema::create('appraisal_file_cleanup', function (Blueprint $t): void {
            $t->id();
            $t->string('disk', 80);
            $t->text('path');
            $t->string('path_hash', 64)->unique();
            $t->unsignedInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamps();
        });
    }
}
