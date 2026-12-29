<?php

namespace Cheft\Appraisal\Persistence\Schema;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Additive delivery evidence for document-bound OTP challenges. */
final class SignatureSchema
{
    public const COLUMNS = ['destination_snapshot', 'destination_digest', 'delivery_state', 'sms_log_id', 'superseded_at'];

    public static function install(): void
    {
        if (! Schema::hasTable('appraisal_signature_challenges')) {
            throw new RuntimeException('Versioned appraisal signature storage is required.');
        }
        $missing = array_values(array_filter(self::COLUMNS, fn (string $column): bool => ! Schema::hasColumn('appraisal_signature_challenges', $column)));
        if ($missing === []) {
            return;
        }
        self::alter(function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                match ($column) {
                    'destination_snapshot' => $table->longText($column)->nullable(),
                    'destination_digest' => $table->char($column, 64)->nullable(),
                    'delivery_state' => $table->string($column, 20)->default('pending'),
                    // The core may purge SMS reports; signature evidence must remain.
                    'sms_log_id' => $table->unsignedBigInteger($column)->nullable(),
                    'superseded_at' => $table->timestamp($column)->nullable(),
                };
            }
        });
    }

    public static function rollback(): void
    {
        if (! Schema::hasTable('appraisal_signature_challenges')) {
            return;
        }
        $present = array_values(array_filter(self::COLUMNS, fn (string $column): bool => Schema::hasColumn('appraisal_signature_challenges', $column)));
        if ($present === []) {
            return;
        }
        foreach ($present as $column) {
            $query = DB::table('appraisal_signature_challenges');
            $column === 'delivery_state' ? $query->where($column, '!=', 'pending') : $query->whereNotNull($column);
            if ($query->exists()) {
                throw new RuntimeException('Document signature delivery evidence exists; rollback requires a matching backup.');
            }
        }
        self::alter(fn (Blueprint $table) => $table->dropColumn($present));
    }

    private static function alter(callable $change): void
    {
        $triggers = [];
        if (DB::getDriverName() === 'sqlite') {
            $triggers = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ?", ['appraisal_signature_challenges']);
            if (DB::transactionLevel() > 0) {
                DB::statement('PRAGMA defer_foreign_keys = ON');
            }
        }
        Schema::table('appraisal_signature_challenges', $change);
        foreach ($triggers as $trigger) {
            if (! DB::table('sqlite_master')->where('type', 'trigger')->where('name', $trigger->name)->exists()) {
                DB::unprepared($trigger->sql);
            }
        }
        if (DB::getDriverName() === 'sqlite' && DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('Signature schema left an invalid foreign-key reference.');
        }
    }
}
