<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appraisal_file_cleanup', function (Blueprint $table) {
            $table->id();

            $table->string('disk', 50);
            $table->text('path');
            $table->string('path_hash', 64)->unique();

            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appraisal_file_cleanup');
    }
};