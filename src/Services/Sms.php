<?php

namespace Cheft\Appraisal\Services;

use App\Sms\SmsDeliveryException;
use App\Sms\SmsManager;
use Cheft\Appraisal\Models\Message;
use Illuminate\Support\Facades\DB;

class Sms
{
    public function send(string $event, string $mobile, array $values, array $context = []): void
    {
        app(SmsManager::class)->send('appraisal_'.$event, $mobile, $values, $context);
    }

    public function enqueue(string $event, $case): void
    {
        $message = Message::create([
            'event' => $event, 'mobile' => $case->user->mobile, 'case_id' => $case->id,
            'payload' => ['tracking' => $case->tracking], 'available_at' => now(),
        ]);
        app(SmsManager::class)->record('appraisal_'.$event, $message->mobile, [
            'operation_key' => 'appraisal-message:'.$message->id,
            'user_id' => $case->user_id,
            'reference' => 'appraisal:'.$case->tracking,
        ]);
    }

    public function deliver(Message $message): void
    {
        $claimed = DB::transaction(function () use ($message) {
            $row = Message::whereKey($message->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, ['pending', 'failed']) || $row->available_at->isFuture()) {
                return false;
            }
            $row->update(['status' => 'sending', 'attempts' => $row->attempts + 1]);

            return true;
        });
        if (! $claimed) {
            return;
        }
        try {
            $this->send($message->event, $message->mobile, $message->payload, [
                'operation_key' => 'appraisal-message:'.$message->id,
                'user_id' => $message->appraisalCase?->user_id,
                'reference' => $message->appraisalCase ? 'appraisal:'.$message->appraisalCase->tracking : null,
            ]);
            $message->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (SmsDeliveryException $exception) {
            // Unknown delivery is not retried automatically: it could duplicate an SMS.
            $message->update(['status' => $exception->uncertain ? 'uncertain' : 'failed', 'available_at' => now()->addMinutes(10)]);
        } catch (\Throwable $exception) {
            $message->update(['status' => 'failed', 'available_at' => now()->addMinutes(10)]);
        }
    }

    public function flush(int $limit = 20): void
    {
        foreach (Message::whereIn('status', ['pending', 'failed'])->where('attempts', '<', 5)
            ->where('available_at', '<=', now())->orderBy('id')->limit($limit)->get() as $message) {
            $this->deliver($message);
        }
    }
}
