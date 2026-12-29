<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ReleaseAuthorization extends Record
{
    protected $table = 'appraisal_release_authorizations';

    protected function casts(): array
    {
        return [
            'custody_session_id' => 'integer',
            'authorized_by' => 'integer',
            'recipient_user_id' => 'integer',
            'recipient_snapshot' => 'array',
            'valid_until' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
        ];
    }

    public function custodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function recipientUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function movement(): HasOne
    {
        return $this->hasOne(CustodyMovement::class, 'release_authorization_id');
    }
}
