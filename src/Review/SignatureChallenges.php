<?php

namespace Cheft\Appraisal\Review;

use App\Models\SmsLog;
use App\Models\User;
use App\Sms\SmsDeliveryException;
use App\Sms\SmsManager;
use App\Support\MobileNumber;
use Cheft\Appraisal\Intake\Operations;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CommissionMinutes;
use Cheft\Appraisal\Models\Next\ContractVersion;
use Cheft\Appraisal\Models\Next\ReportVersion;
use Cheft\Appraisal\Models\Next\Signature;
use Cheft\Appraisal\Models\Next\SignatureChallenge;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/** Internal signing primitive; callers supply locked, current document authorization. */
final class SignatureChallenges
{
    public const EXPIRES_IN = 300;

    public const REQUEST_INTERVAL = 60;

    public const HOURLY_LIMIT = 10;

    public const MAX_ATTEMPTS = 5;

    /**
     * $prepare(CaseFile): ['digest' => string, 'capacity' => array] must lock and
     * authorize the current document. SMS transport never runs in its transaction.
     */
    public function request(int $caseId, string $target, int $targetId, int $actorId, string $sessionId, callable $prepare): SignatureChallenge
    {
        $this->outsideTransaction();
        [$column, $party] = $this->target($target);
        $sessionHash = $this->sessionHash($sessionId);
        [$challenge, $code, $mobile] = DB::transaction(function () use ($caseId, $target, $targetId, $actorId, $prepare, $column, $party, $sessionHash): array {
            [$case, $user, $mobile] = $this->lockIdentity($caseId, $actorId);
            $document = $this->prepare($case, $target, $targetId, $prepare);
            if (Signature::where($column, $targetId)->where('party', $party)->exists()) {
                throw ValidationException::withMessages(['signature' => 'This document has already been signed.']);
            }
            $requests = SignatureChallenge::where('user_id', $user->id);
            if ((clone $requests)->where('created_at', '>', now()->subSeconds(self::REQUEST_INTERVAL))->exists()
                || (clone $requests)->where('created_at', '>', now()->subHour())->count() >= self::HOURLY_LIMIT) {
                throw ValidationException::withMessages(['signature' => 'Wait before requesting another signature code.']);
            }
            SignatureChallenge::where($column, $targetId)->where('party', $party)
                ->whereNull('used_at')->whereNull('superseded_at')->update(['superseded_at' => now()]);
            $code = (string) random_int(100000, 999999);
            $challenge = SignatureChallenge::create([
                'user_id' => $user->id, 'purpose' => $target, $column => $targetId, 'party' => $party,
                'content_digest' => $document['digest'], 'code_hash' => Hash::make($code), 'session_hash' => $sessionHash,
                'destination_snapshot' => $mobile, 'destination_digest' => hash('sha256', $mobile),
                'delivery_state' => 'pending', 'attempts' => 0, 'expires_at' => now()->addSeconds(self::EXPIRES_IN),
            ]);

            return [$challenge, $code, $mobile];
        }, 3);

        $this->send($challenge, $code, $mobile, $caseId, $actorId);

        return $challenge->fresh();
    }

    /**
     * Invalid verification returns an error after its attempt counter commits.
     * $finalize(Signature) executes atomically with consuming the challenge.
     */
    public function confirm(int $caseId, string $target, int $targetId, int $actorId, string $sessionId, string $challengeId, string $code, callable $prepare, callable $finalize): Signature
    {
        $this->outsideTransaction();
        [$column, $party] = $this->target($target);
        $sessionHash = $this->sessionHash($sessionId);
        $result = DB::transaction(function () use ($caseId, $target, $targetId, $actorId, $challengeId, $code, $prepare, $finalize, $column, $party, $sessionHash): Signature|string {
            [$case, $user, $mobile] = $this->lockIdentity($caseId, $actorId);
            $document = $this->prepare($case, $target, $targetId, $prepare);
            $challenge = SignatureChallenge::whereKey($challengeId)->where($column, $targetId)->where('purpose', $target)
                ->where('party', $party)->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $challenge) {
                return 'The signature code is invalid or unavailable.';
            }
            $this->recoverDelivery($challenge);
            $bindingValid = hash_equals((string) $challenge->session_hash, $sessionHash)
                && hash_equals((string) $challenge->content_digest, $document['digest'])
                && hash_equals((string) $challenge->destination_digest, hash('sha256', $mobile))
                && $challenge->destination_snapshot === $mobile
                && $challenge->superseded_at === null
                && in_array($challenge->delivery_state, ['sent', 'uncertain'], true);
            $existing = Signature::where($column, $targetId)->where('party', $party)->first();
            if ($existing) {
                if ($bindingValid && $challenge->used_at !== null && $existing->challenge_id === $challenge->id
                    && (int) $existing->user_id === $actorId && hash_equals((string) $existing->content_digest, $document['digest'])) {
                    return $existing;
                }

                return 'This document has already been signed.';
            }
            if ($challenge->used_at !== null || $challenge->attempts >= self::MAX_ATTEMPTS) {
                return 'The signature code is invalid or unavailable.';
            }
            $normalized = strtr(trim($code), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
            if (! $bindingValid || ! $challenge->expires_at->isFuture()
                || ! preg_match('/\A[0-9]{6}\z/', $normalized) || ! $this->matches($normalized, $challenge->code_hash)) {
                $challenge->forceFill(['attempts' => $challenge->attempts + 1])->save();

                return 'The signature code is invalid or unavailable.';
            }
            $challenge->forceFill(['used_at' => now()])->save();
            $signature = Signature::create([
                $column => $targetId, 'party' => $party, 'user_id' => $actorId,
                'capacity_snapshot' => $document['capacity'], 'content_digest' => $document['digest'], 'challenge_id' => $challenge->id,
                'signed_at' => now(), 'evidence' => [
                    'method' => 'sms_otp', 'challenge_id' => $challenge->id, 'session_hash' => $sessionHash,
                    'destination' => $mobile, 'destination_digest' => $challenge->destination_digest,
                    'delivery_state' => $challenge->delivery_state, 'sms_log_id' => $challenge->sms_log_id,
                    'confirmed_at' => now()->toIso8601String(),
                ],
            ]);
            $finalize($signature);

            return $signature;
        }, 3);
        if (is_string($result)) {
            throw ValidationException::withMessages(['code' => $result]);
        }

        return $result;
    }

    /** The caller must independently re-authorize current access to the document. */
    public function authorizeReplay(Signature $signature, int $actorId, string $sessionId): void
    {
        $persisted = Signature::findOrFail($signature->getKey());
        $challenge = SignatureChallenge::find($persisted->challenge_id);
        $user = User::withTrashed()->find($actorId);
        $purpose = match (true) {
            $persisted->report_id !== null && $persisted->party === 'expert' => 'report',
            $persisted->minutes_id !== null && $persisted->party === 'commission' => 'minutes',
            $persisted->contract_id !== null && $persisted->party === 'applicant' => 'contract_applicant',
            $persisted->contract_id !== null && $persisted->party === 'ravi' => 'contract_ravi',
            default => null,
        };
        if (! $challenge || $purpose === null || $challenge->purpose !== $purpose
            || ! $user || $user->trashed() || $user->isRestricted() || ! $user->mobile_verified_at
            || (int) $persisted->user_id !== $actorId || (int) $challenge->user_id !== $actorId) {
            throw new AuthorizationException('This signature replay is unavailable.');
        }
        try {
            $mobile = MobileNumber::normalize((string) $user->mobile);
        } catch (InvalidArgumentException) {
            throw new AuthorizationException('This signature replay is unavailable.');
        }
        if ($challenge->used_at === null || $challenge->superseded_at !== null
            || ! in_array($challenge->delivery_state, ['sent', 'uncertain'], true)
            || ! hash_equals((string) $challenge->session_hash, $this->sessionHash($sessionId))
            || ! hash_equals((string) $challenge->content_digest, (string) $persisted->content_digest)
            || ! hash_equals((string) $challenge->destination_digest, hash('sha256', $mobile))
            || $challenge->destination_snapshot !== $mobile
            || $persisted->report_id !== $challenge->report_id || $persisted->minutes_id !== $challenge->minutes_id
            || $persisted->contract_id !== $challenge->contract_id || $persisted->party !== $challenge->party) {
            throw new AuthorizationException('This signature replay is unavailable.');
        }
    }

    private function send(SignatureChallenge $challenge, string $code, string $mobile, int $caseId, int $actorId): void
    {
        $transportStarted = false;
        try {
            $sms = app(SmsManager::class);
            $context = ['operation_key' => 'appraisal-signature:'.$challenge->id, 'user_id' => $actorId, 'reference' => 'appraisal-case:'.$caseId];
            $channel = $challenge->contract_id !== null ? 'appraisal_contract_signature' : 'appraisal_signature';
            $log = $sms->record($channel, $mobile, $context);
            $challenge->forceFill(['sms_log_id' => $log->id])->save();
            $transportStarted = true;
            $sms->send($channel, $mobile, ['code' => $code], $context);
            $state = $this->deliveryState($log->fresh()?->status);
        } catch (SmsDeliveryException $error) {
            $state = $error->uncertain ? 'uncertain' : $this->recordedDelivery($challenge, false);
        } catch (Throwable) {
            // Preserve a committed core delivery result even when a later local
            // callback fails. Missing transport evidence must not imply delivery.
            $state = $this->recordedDelivery($challenge, $transportStarted);
        } finally {
            unset($code);
        }
        $challenge->forceFill(['delivery_state' => $state])->save();
        if ($state === 'failed') {
            // Provider exception chains can contain sensitive request details.
            throw new SmsDeliveryException('The signature code could not be sent.');
        }
    }

    private function recordedDelivery(SignatureChallenge $challenge, bool $transportStarted): string
    {
        if (! $challenge->sms_log_id) {
            return 'failed';
        }
        try {
            return $this->deliveryState(SmsLog::whereKey($challenge->sms_log_id)->value('status'));
        } catch (Throwable) {
            return $transportStarted ? 'uncertain' : 'failed';
        }
    }

    private function matches(string $code, string $hash): bool
    {
        try {
            return Hash::check($code, $hash);
        } catch (\RuntimeException) {
            return false;
        }
    }

    private function recoverDelivery(SignatureChallenge $challenge): void
    {
        if ($challenge->delivery_state === 'pending' && $challenge->sms_log_id) {
            $state = $this->deliveryState(SmsLog::whereKey($challenge->sms_log_id)->value('status'));
            if (in_array($state, ['sent', 'uncertain'], true)) {
                $challenge->forceFill(['delivery_state' => $state])->save();
            }
        }
    }

    private function deliveryState(?string $status): string
    {
        return match ($status) {
            'accepted', 'delivered' => 'sent',
            'sending', 'uncertain', 'unknown' => 'uncertain',
            default => 'failed',
        };
    }

    private function lockIdentity(int $caseId, int $actorId): array
    {
        // All signing entry points use signer User -> Case -> domain document ->
        // challenge. This matches the core payment User -> Case lock order.
        $user = User::withTrashed()->whereKey($actorId)->lockForUpdate()->first();
        if (! $user || $user->trashed() || $user->isRestricted() || ! $user->mobile_verified_at || ! is_string($user->mobile)) {
            throw new AuthorizationException('A current verified mobile is required for signing.');
        }
        try {
            $mobile = MobileNumber::normalize($user->mobile);
        } catch (InvalidArgumentException) {
            throw new AuthorizationException('A supported verified mobile is required for signing.');
        }
        $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);

        return [$case, $user, $mobile];
    }

    private function prepare(CaseFile $case, string $target, int $targetId, callable $prepare): array
    {
        $document = $prepare($case);
        if (! is_array($document) || ! is_string($document['digest'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $document['digest'])
            || ! is_array($document['capacity'] ?? null)) {
            throw new DomainException('A bounded document digest and signing capacity are required.');
        }
        Operations::fingerprint($document['capacity']);
        $belongs = match ($target) {
            'report' => ReportVersion::whereKey($targetId)->where('case_id', $case->id)->exists(),
            'minutes' => CommissionMinutes::whereKey($targetId)->whereHas('commission', fn ($query) => $query->where('case_id', $case->id))->exists(),
            'contract_applicant', 'contract_ravi' => ContractVersion::whereKey($targetId)->where('case_id', $case->id)->exists(),
            default => false,
        };
        if (! $belongs) {
            throw new AuthorizationException('The document does not belong to this case.');
        }

        return $document;
    }

    private function target(string $target): array
    {
        return match ($target) {
            'report' => ['report_id', 'expert'],
            'minutes' => ['minutes_id', 'commission'],
            'contract_applicant' => ['contract_id', 'applicant'],
            'contract_ravi' => ['contract_id', 'ravi'],
            default => throw new DomainException('This document signing purpose is unavailable.'),
        };
    }

    public function sessionHash(string $sessionId): string
    {
        if ($sessionId === '' || strlen($sessionId) > 256) {
            throw ValidationException::withMessages(['signature' => 'A current session is required for signing.']);
        }

        return hash('sha256', $sessionId);
    }

    private function outsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new DomainException('Document signing must start outside a database transaction.');
        }
    }
}
