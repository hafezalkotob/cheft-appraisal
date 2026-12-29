<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SignatureChallenge extends Record
{
    use HasUuids;

    protected $table = 'appraisal_signature_challenges';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $attributes = ['delivery_state' => 'pending'];

    protected $hidden = ['code_hash', 'session_hash', 'content_digest', 'destination_snapshot', 'destination_digest'];

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime',
            'superseded_at' => 'immutable_datetime', 'sms_log_id' => 'integer', 'destination_snapshot' => 'encrypted'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class, 'report_id');
    }

    public function minutes(): BelongsTo
    {
        return $this->belongsTo(CommissionMinutes::class, 'minutes_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ContractVersion::class, 'contract_id');
    }

    public function signature(): HasOne
    {
        return $this->hasOne(Signature::class, 'challenge_id');
    }
}
