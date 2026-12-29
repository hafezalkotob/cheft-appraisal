<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Cheft\Appraisal\Persistence\DocumentVocabulary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class VersionedSchema
{
    public const NEW_TABLES = [
        ...DefinitionSchema::TABLES,
        ...ExecutionSchema::TABLES,
        ...CustodySchema::TABLES,
        ...DocumentSchema::TABLES,
        ...AnswerSchema::TABLES,
    ];

    public const ADDED_COLUMNS = [
        ...DefinitionSchema::ADDED_COLUMNS,
        ...ExecutionSchema::ADDED_COLUMNS,
    ];

    public static function install(): void
    {
        if (! in_array(DB::getDriverName(), ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Versioned appraisal persistence requires SQLite or MySQL.');
        }
        if (DB::connection()->getTablePrefix() !== '') {
            throw new RuntimeException('Versioned appraisal persistence requires an empty database table prefix.');
        }
        if (DB::getDriverName() === 'mysql' && (DB::connection()->isMaria() || version_compare(DB::connection()->getServerVersion(), '8.0.16', '<'))) {
            throw new RuntimeException('Versioned appraisal persistence requires MySQL 8.0.16+ with enforced CHECK constraints.');
        }
        foreach (['users', 'appraisal_cases', 'appraisal_categories', 'appraisal_media', 'tickets', 'ticket_messages', 'payment_orders', 'sms_logs'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Required schema is missing: '.$table);
            }
        }
        foreach (self::NEW_TABLES as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException('Versioned schema already exists or a previous DDL run was interrupted: '.$table);
            }
        }
        self::deferSqliteReferences();
        Columns::reset();
        DefinitionSchema::create();
        ExecutionSchema::create();
        CustodySchema::create();
        DocumentSchema::create();
        AnswerSchema::create();
        SignatureSchema::install();
        self::checks();
        Columns::install();
        self::assertSqliteReferences();
    }

    private static function checks(): void
    {
        foreach (DocumentVocabulary::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $values) {
                $nonNull = array_filter($values, fn ($value): bool => $value !== null);
                $expression = '{'.$column."} IN ('".implode("','", $nonNull)."')";
                if (in_array(null, $values, true)) {
                    $expression = '{'.$column.'} IS NULL OR '.$expression;
                }
                Columns::check($table, $expression);
            }
        }
        foreach ([
            'appraisal_applicant_submissions' => ['declared_value_rial'],
            'appraisal_report_versions' => ['valuation_rial'],
            'appraisal_commission_minutes' => ['valuation_rial'],
            'appraisal_certificates' => ['valuation_rial'],
            'appraisal_visit_quotes' => ['base_rial', 'total_rial'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                Columns::check($table, '{'.$column.'} IS NULL OR {'.$column.'} >= 0');
            }
        }
        Columns::check('appraisal_charges', '{amount_rial} > 0');
        Columns::check('appraisal_applicant_submissions', '({declared_price_known} = 0 AND {declared_value_rial} IS NULL) OR ({declared_price_known} = 1 AND {declared_value_rial} IS NOT NULL AND {declared_value_rial} >= 0)');
        Columns::check('appraisal_workflow_runs', OperationsSchema::RUN_CHECK);
        foreach (['appraisal_signatures', 'appraisal_signature_challenges'] as $table) {
            Columns::check($table, "({contract_id} IS NOT NULL AND {party} IN ('applicant','ravi')) OR ({report_id} IS NOT NULL AND {party} = 'expert') OR ({minutes_id} IS NOT NULL AND {party} = 'commission')");
        }
    }

    /** A normal rollback must not destroy records created using this schema. */
    public static function rollback(): void
    {
        foreach (self::NEW_TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Versioned appraisal data exists; rollback requires a matching backup.');
            }
        }
        foreach (self::ADDED_COLUMNS as $table => $columns) {
            foreach (array_diff($columns, ['lock_version', 'visibility', 'state']) as $column) {
                if (Schema::hasColumn($table, $column) && DB::table($table)->whereNotNull($column)->exists()) {
                    throw new RuntimeException('Versioned appraisal references exist; rollback is refused.');
                }
            }
        }
        self::dropForPurge();
    }

    /** Only the explicitly authorized package purge may bypass the empty-data guard. */
    public static function dropForPurge(): void
    {
        self::deferSqliteReferences();
        foreach (array_merge(self::NEW_TABLES, array_keys(self::ADDED_COLUMNS)) as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $foreign) {
                $added = self::ADDED_COLUMNS[$table] ?? [];
                if (! in_array($table, self::NEW_TABLES, true) && ! array_intersect($foreign['columns'], $added)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $blueprint) use ($foreign): void {
                    $blueprint->dropForeign(DB::getDriverName() === 'sqlite' ? $foreign['columns'] : $foreign['name']);
                });
            }
        }
        foreach (array_reverse(self::NEW_TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::ADDED_COLUMNS as $table => $columns) {
            $present = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));
            if ($present) {
                foreach (Schema::getIndexes($table) as $index) {
                    if (str_starts_with($index['name'], 'av3_') && array_intersect($index['columns'], $present)) {
                        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                            $index['unique'] ? $blueprint->dropUnique($index['name']) : $blueprint->dropIndex($index['name']);
                        });
                    }
                }
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($present));
            }
        }
        self::assertSqliteReferences();
    }

    private static function deferSqliteReferences(): void
    {
        if (DB::getDriverName() === 'sqlite' && DB::transactionLevel() > 0) {
            // SQLite rebuilds referenced tables during ALTER. Defer, do not disable,
            // foreign-key enforcement until the rebuilt table is present again.
            DB::statement('PRAGMA defer_foreign_keys = ON');
        }
    }

    private static function assertSqliteReferences(): void
    {
        if (DB::getDriverName() === 'sqlite' && DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('Appraisal DDL left an invalid foreign-key reference.');
        }
    }
}
