<?php

namespace Cheft\Appraisal\Console;

use App\Models\SmsLog;
use Cheft\Appraisal\Models\AppraisalCase;
use Cheft\Appraisal\Models\Message;
use Cheft\Appraisal\Models\Otp;
use Cheft\Appraisal\Services\FileCleanup;
use Cheft\Appraisal\Services\Sms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class Maintain extends Command
{
    protected $signature = 'appraisal:maintain';

    protected $description =
        'Deliver notifications, clean expired OTPs, trash abandoned drafts and clean permanently deleted case files';

    public function handle(): int
    {
        // Mark stalled deliveries as uncertain.
        Message::where('status', 'sending')
            ->where('updated_at', '<', now()->subMinutes(15))
            ->update([
                'status' => 'uncertain',
            ]);

        // Cancel queued notifications belonging to trashed cases.
        DB::table('appraisal_messages')
            ->whereIn('status', ['pending', 'failed'])
            ->whereIn(
                'case_id',
                AppraisalCase::onlyTrashed()->select('id')
            )
            ->update([
                'status' => 'cancelled',
                'updated_at' => now(),
            ]);

        SmsLog::where('module', 'appraisal')
            ->whereIn('status', ['queued', 'failed'])
            ->where('operation_key', 'like', 'appraisal-message:%')
            ->chunkById(100, function ($logs) {
                $ids = $logs->map(fn ($log) => substr($log->operation_key, strlen('appraisal-message:')));
                $messages = Message::whereIn('id', $ids)->pluck('status', 'id');
                $cancelled = $logs->filter(function ($log) use ($messages) {
                    $id = substr($log->operation_key, strlen('appraisal-message:'));

                    return ! isset($messages[$id]) || $messages[$id] === 'cancelled';
                })->pluck('id');
                SmsLog::whereIn('id', $cancelled)->update(['status' => 'cancelled']);
            });

        // Deliver pending notifications.
        app(Sms::class)->flush(100);

        // Remove old expired OTP challenges.
        Otp::where('expires_at', '<', now()->subDay())
            ->delete();

        // Move abandoned drafts to trash without deleting their files.
        $cutoff = now()->subDays(7);

        $drafts = AppraisalCase::where('status', 'draft')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->limit(100)
            ->get();

        $trashedCount = 0;

        foreach ($drafts as $case) {
            $moved = DB::transaction(function () use ($case, $cutoff) {
                $locked = AppraisalCase::whereKey($case->id)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $locked
                    || $locked->status !== 'draft'
                    || $locked->updated_at->gte($cutoff)
                ) {
                    return false;
                }

                DB::table('appraisal_otps')
                    ->where('case_id', $locked->id)
                    ->whereNull('used_at')
                    ->update([
                        'used_at' => now(),
                        'updated_at' => now(),
                    ]);

                DB::table('appraisal_messages')
                    ->where('case_id', $locked->id)
                    ->whereIn('status', ['pending', 'failed'])
                    ->update([
                        'status' => 'cancelled',
                        'updated_at' => now(),
                    ]);

                $locked->revision++;
                $locked->save();
                $locked->delete();

                return true;
            });

            if ($moved) {
                $trashedCount++;
            }
        }

        // Remove files queued after permanent case deletion.
        $removedFiles = app(FileCleanup::class)->run(100);

        $this->info('Maintenance completed.');

        $this->line(
            "Abandoned drafts moved to trash: {$trashedCount}"
        );

        $this->line(
            "Permanently deleted case files cleaned: {$removedFiles}"
        );

        return self::SUCCESS;
    }
}
