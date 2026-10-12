<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appraisal_cases', function (Blueprint $table) {
            $table->timestamp('first_assigned_at')->nullable();
        });

        // Mark existing cases that have already been assigned.
        DB::table('appraisal_cases')
            ->whereNull('first_assigned_at')
            ->where(function ($query) {
                $query->whereNotNull('expert_id')
                    ->orWhereIn('status', [
                        'assigned',
                        'reviewing',
                        'needs_information',
                        'finalized',
                    ])
                    ->orWhereExists(function ($events) {
                        $events->selectRaw('1')
                            ->from('appraisal_events')
                            ->whereColumn(
                                'appraisal_events.case_id',
                                'appraisal_cases.id'
                            )
                            ->where('appraisal_events.action', 'assigned');
                    });
            })
            ->update([
                'first_assigned_at' => DB::raw('updated_at'),
            ]);
    }

    public function down(): void
    {
        Schema::table('appraisal_cases', function (Blueprint $table) {
            $table->dropColumn('first_assigned_at');
        });
    }
};