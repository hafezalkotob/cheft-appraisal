<?php

namespace Cheft\Appraisal\Services;

use Cheft\Appraisal\Models\Otp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Otps
{
    public function issue(Request $r, string $purpose, string $mobile, ?int $userId = null, ?int $caseId = null, ?string $digest = null): Otp
    {
        $key = 'appraisal-otp:'.hash('sha256', $purpose.$mobile);
        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw ValidationException::withMessages([
                'code' => __('appraisal::ui.signature_otp_wait'),
            ]);
        }
        RateLimiter::hit($key, 60);
        $code = (string) random_int(100000, 999999);
        $otp = new Otp;
        $otp->id = (string) Str::uuid();
        $otp->fill([
            'purpose' => $purpose, 'mobile' => $mobile, 'user_id' => $userId, 'case_id' => $caseId,
            'digest' => $digest, 'code_hash' => Hash::make($code),
            'session_hash' => hash('sha256', $r->session()->getId()),
            'expires_at' => now()->addMinutes(config('appraisal.otp_minutes')),
        ]);
        $otp->save();
        try {
            app(Sms::class)->send('signature', $mobile, ['code' => $code], [
                'user_id' => $userId,
                'reference' => $caseId ? 'appraisal-case:'.$caseId : 'appraisal-signature',
            ]);
        } catch (\Throwable $e) {
            $otp->delete();
            throw ValidationException::withMessages([
                'code' => __('appraisal::ui.signature_otp_send_failed'),
            ]);
        }

        return $otp;
    }

    // Must run inside a transaction. Return error instead of throwing so failed-attempt counts commit.
    public function consume(Request $r, string $id, string $purpose, string $mobile, ?int $userId = null, ?int $caseId = null, ?string $digest = null): ?string
    {
        $otp = Otp::whereKey($id)->lockForUpdate()->first();
        if (! $otp || $otp->purpose !== $purpose || $otp->mobile !== $mobile ||
            (int) $otp->user_id !== (int) $userId || (int) $otp->case_id !== (int) $caseId ||
            $otp->digest !== $digest || ! hash_equals($otp->session_hash, hash('sha256', $r->session()->getId())) ||
            $otp->used_at || $otp->expires_at->isPast() || $otp->attempts >= config('appraisal.otp_attempts')) {
            return __('appraisal::ui.signature_otp_invalid');
        }
        $otp->attempts++;
        if (! Hash::check((string) $r->input('code'), $otp->code_hash)) {
            $otp->save();

            return __('appraisal::ui.signature_otp_incorrect');
        }
        $otp->used_at = now();
        $otp->save();

        return null;
    }
}
