<?php

namespace Cheft\Appraisal\Services;

use App\Models\Setting;
use App\Sms\SmsIrGateway;
use App\Sms\IranPayamakGateway;
use Cheft\Appraisal\Models\Message;
use Illuminate\Support\Facades\DB;

class Sms
{
    public function send(string $event, string $mobile, array $values): void
    {
        $provider = Setting::valueFor('appraisal', $event.'_provider', 'smsir');
        $id = Setting::valueFor('appraisal', $event.'_pattern');
        $mapping = json_decode(Setting::valueFor('appraisal', $event.'_mapping', '{}'), true);
        if (! $id || ! is_array($mapping) || array_diff(array_keys($values), array_keys($mapping))) {
            throw new \RuntimeException(
                __('appraisal::ui.sms_pattern_configuration_required')
            );
        }
        $parameters = [];
        foreach ($values as $name => $value) {
            $parameters[$mapping[$name]] = (string) $value;
        }
        $gateway = match ($provider) {
            'smsir' => app(SmsIrGateway::class),
            'iranpayamak' => app(IranPayamakGateway::class),
            default => throw new \RuntimeException(
                __('appraisal::ui.sms_gateway_invalid')
            ),
        };
        $gateway->send($mobile, (string) $id, $parameters);
    }

    public function enqueue(string $event, $case): void
    {
        Message::create([
            'event' => $event, 'mobile' => $case->applicant->mobile, 'case_id' => $case->id,
            'payload' => ['tracking' => $case->tracking], 'available_at' => now(),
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
        if (! $claimed) { return; }
        try {
            $this->send($message->event, $message->mobile, $message->payload);
            $message->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (\App\Sms\SmsDeliveryException $exception) {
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
