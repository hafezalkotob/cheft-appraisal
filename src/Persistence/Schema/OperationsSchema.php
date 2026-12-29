<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class OperationsSchema
{
    public const PREVIOUS_RUN_CHECK = "({lifecycle} IN ('draft','active','paused') AND {closure_reason} IS NULL AND {closed_at} IS NULL) OR ({lifecycle} = 'closed' AND {closure_reason} IN ('rejected','withdrawn','appraised_only','contract_completed') AND {closed_at} IS NOT NULL)";

    public const RUN_CHECK = "({lifecycle} IN ('draft','active','paused') AND {closure_reason} IS NULL AND {closed_at} IS NULL) OR ({lifecycle} = 'closed' AND (({kind} = 'main' AND {closure_reason} IN ('rejected','withdrawn','appraised_only','contract_completed')) OR ({kind} = 'followup' AND {closure_reason} = 'completed')) AND {closed_at} IS NOT NULL)";

    public static function install(): void
    {
        if (! Schema::hasColumn('appraisal_charges', 'run_id')) {
            throw new RuntimeException('Versioned appraisal charges must exist before operations upgrade.');
        }
        $expression = preg_replace('/\{([a-z_]+)\}/', '$1', self::RUN_CHECK);
        if (DB::table('appraisal_workflow_runs')->whereRaw('NOT COALESCE(('.$expression.'), 0)')->exists()) {
            throw new RuntimeException('An existing execution requires explicit lifecycle migration before the operations upgrade.');
        }
        if (! self::nullable()) {
            self::changeNullable(true);
        }
        self::replaceRunCheck(self::PREVIOUS_RUN_CHECK, self::RUN_CHECK);
    }

    public static function rollback(): void
    {
        if (! Schema::hasColumn('appraisal_charges', 'run_id')) {
            return;
        }
        if (DB::table('appraisal_charges')->whereNull('run_id')->exists()) {
            throw new RuntimeException('Pre-submission charges exist; rollback would lose financial history.');
        }
        if (DB::table('appraisal_workflow_runs')->where('kind', 'followup')->where('lifecycle', 'closed')->exists()) {
            throw new RuntimeException('Completed independent work exists; rollback would invalidate its history.');
        }
        self::replaceRunCheck(self::RUN_CHECK, self::PREVIOUS_RUN_CHECK);
        if (self::nullable()) {
            self::changeNullable(false);
        }
    }

    private static function changeNullable(bool $nullable): void
    {
        // SQLite's ALTER rebuild drops custom constraint triggers; retain their exact DDL.
        $triggers = DB::getDriverName() === 'sqlite'
            ? DB::select("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = 'appraisal_charges' AND sql IS NOT NULL") : [];
        if (DB::getDriverName() === 'sqlite' && DB::transactionLevel() > 0) {
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
        Schema::table('appraisal_charges', fn (Blueprint $table) => $table->unsignedBigInteger('run_id')->nullable($nullable)->change());
        foreach ($triggers as $trigger) {
            DB::unprepared($trigger->sql);
        }
        if (DB::getDriverName() === 'sqlite' && DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('Operations DDL left an invalid foreign-key reference.');
        }
    }

    private static function replaceRunCheck(string $from, string $to): void
    {
        $table = 'appraisal_workflow_runs';
        $old = Columns::name('ck', $table, $from);
        $new = Columns::name('ck', $table, $to);
        if (DB::getDriverName() === 'sqlite') {
            $row = preg_replace('/\{([a-z_]+)\}/', 'NEW.$1', $to);
            foreach (['INSERT' => 'ins', 'UPDATE' => 'upd'] as $event => $suffix) {
                DB::unprepared("CREATE TRIGGER IF NOT EXISTS {$new}_{$suffix} BEFORE {$event} ON {$table} WHEN NOT COALESCE(({$row}), 0) BEGIN SELECT RAISE(ABORT, 'Invalid appraisal persistence constraint'); END");
                DB::unprepared("DROP TRIGGER IF EXISTS {$old}_{$suffix}");
            }
        } elseif (DB::getDriverName() === 'mysql') {
            $exists = fn (string $name): bool => DB::table('information_schema.TABLE_CONSTRAINTS')->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', $table)->where('CONSTRAINT_NAME', $name)->exists();
            if (! $exists($new)) {
                $row = preg_replace('/\{([a-z_]+)\}/', '`$1`', $to);
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$new} CHECK (COALESCE(({$row}), 0) = 1)");
            }
            if ($exists($old)) {
                DB::statement("ALTER TABLE {$table} DROP CHECK {$old}");
            }
        } else {
            throw new RuntimeException('Operations upgrades support SQLite and MySQL only.');
        }
    }

    private static function nullable(): bool
    {
        foreach (Schema::getColumns('appraisal_charges') as $column) {
            if ($column['name'] === 'run_id') {
                return (bool) $column['nullable'];
            }
        }

        return false;
    }
}
