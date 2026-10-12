<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appraisal_correspondences', function (Blueprint $table) {
            $table->id();

            $table->foreignId('case_id')
                ->constrained('appraisal_cases')
                ->restrictOnDelete();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('applicant_id')
                ->nullable()
                ->constrained('appraisal_applicants')
                ->restrictOnDelete();

            $table->string('sender_type', 20);

            $table->string('sender_name', 255);

            $table->string('kind', 30)->default('message');

            $table->text('body');

            $table->timestamps();

            $table->index(['case_id', 'id']);
        });

        Schema::create('appraisal_correspondence_files', function (Blueprint $table) {
            $table->id();

            $table->foreignId('correspondence_id')
                ->constrained('appraisal_correspondences')
                ->restrictOnDelete();

            $table->string('path');

            $table->string('name', 200);

            $table->string('mime', 100);

            $table->unsignedBigInteger('bytes');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appraisal_correspondence_files');
        Schema::dropIfExists('appraisal_correspondences');
    }
};