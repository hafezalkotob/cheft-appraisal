<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Additive upgrade for foundations installed before intake command support. */
final class IntakeSchema
{
    private const REFERENCES = [
        'appraisal_cases' => ['initial_workflow_version_id', 'appraisal_workflow_versions'],
        'appraisal_review_missions' => ['submission_id', 'appraisal_applicant_submissions'],
    ];

    public static function install(): void
    {
        foreach (self::REFERENCES as $table => [$column, $target]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($target)) {
                throw new RuntimeException('Versioned appraisal foundation must be installed before intake.');
            }
        }
        foreach (self::REFERENCES as $table => [$column, $target]) {
            if (Schema::hasColumn($table, $column)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($table, $column, $target): void {
                $blueprint->foreignId($column)->nullable();
                $blueprint->foreign($column, Columns::name('fk', $table, $column))->references('id')->on($target)->restrictOnDelete();
            });
        }
    }

    public static function rollback(): void
    {
        foreach (self::REFERENCES as $table => [$column]) {
            if (Schema::hasColumn($table, $column) && DB::table($table)->whereNotNull($column)->exists()) {
                throw new RuntimeException('Intake references exist; rollback would lose pinned history.');
            }
        }
        foreach (self::REFERENCES as $table => [$column]) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($table, $column): void {
                $blueprint->dropForeign(DB::getDriverName() === 'sqlite' ? [$column] : Columns::name('fk', $table, $column));
                $blueprint->dropColumn($column);
            });
        }
    }
}
