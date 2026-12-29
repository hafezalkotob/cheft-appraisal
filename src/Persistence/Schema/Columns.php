<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Deferred constraints allow explicit foreign keys even for cyclic domain references. */
final class Columns
{
    private static array $references = [];

    private static array $exclusiveTargets = [];

    private static array $checks = [];

    public static function reset(): void
    {
        self::$references = [];
        self::$exclusiveTargets = [];
        self::$checks = [];
    }

    public static function ref(Blueprint $table, string $column, string $target, bool $nullable = false): void
    {
        $definition = $table->foreignId($column);
        if ($nullable) {
            $definition->nullable();
        }
        self::$references[] = [$table->getTable(), $column, $target];
    }

    public static function unique(Blueprint $table, string $name, array $columns): void
    {
        $table->unique($columns, self::name('uq', $name, implode('_', $columns)));
    }

    public static function uuidRef(Blueprint $table, string $column, string $target, bool $nullable = false): void
    {
        $definition = $table->uuid($column);
        if ($nullable) {
            $definition->nullable();
        }
        self::$references[] = [$table->getTable(), $column, $target];
    }

    public static function index(Blueprint $table, string $name, array $columns): void
    {
        $table->index($columns, self::name('ix', $name, implode('_', $columns)));
    }

    public static function oneOf(string $table, array $columns): void
    {
        self::$exclusiveTargets[] = [$table, $columns];
    }

    /** Expressions are source-controlled SQL; {column} tokens refer to the current row. */
    public static function check(string $table, string $expression): void
    {
        self::$checks[] = [$table, $expression];
    }

    public static function name(string $kind, string $table, string $column): string
    {
        return 'av3_'.$kind.'_'.substr(hash('sha256', $table.'.'.$column), 0, 24);
    }

    public static function install(): void
    {
        foreach (self::$references as [$table, $column, $target]) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $column, $target): void {
                $blueprint->foreign($column, self::name('fk', $table, $column))
                    ->references('id')->on($target)->restrictOnDelete();
            });
        }

        foreach (self::$exclusiveTargets as [$table, $columns]) {
            self::check($table, '('.implode(' + ', array_map(fn (string $column): string => '(CASE WHEN {'.$column.'} IS NULL THEN 0 ELSE 1 END)', $columns)).') = 1');
        }
        foreach (self::$checks as [$table, $expression]) {
            $name = self::name('ck', $table, $expression);
            if (DB::getDriverName() === 'sqlite') {
                // SQLite cannot add CHECK after table creation. Enforce both insert and update.
                $rowExpression = preg_replace('/\{([a-z_]+)\}/', 'NEW.$1', $expression);
                foreach (['INSERT' => 'ins', 'UPDATE' => 'upd'] as $event => $suffix) {
                    DB::unprepared("CREATE TRIGGER {$name}_{$suffix} BEFORE {$event} ON {$table} WHEN NOT COALESCE(({$rowExpression}), 0) BEGIN SELECT RAISE(ABORT, 'Invalid appraisal persistence constraint'); END");
                }
            } elseif (DB::getDriverName() === 'mysql') {
                $rowExpression = preg_replace('/\{([a-z_]+)\}/', '`$1`', $expression);
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK (COALESCE(({$rowExpression}), 0) = 1)");
            } else {
                throw new RuntimeException('Versioned appraisal schema is supported on SQLite and MySQL only.');
            }
        }
    }
}
