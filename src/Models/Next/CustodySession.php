<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustodySession extends Record
{
    protected $table = 'appraisal_custody_sessions';

    protected function casts(): array
    {
        return [
            'artwork_id' => 'integer',
            'origin_case_id' => 'integer',
            'received_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'custodian_id' => 'integer',
        ];
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class, 'artwork_id');
    }

    public function originCase(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'origin_case_id');
    }

    public function custodian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custodian_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CustodyMovement::class, 'custody_session_id')
            ->orderBy('occurred_at')
            ->orderBy('id');
    }

    public function releaseAuthorizations(): HasMany
    {
        return $this->hasMany(ReleaseAuthorization::class, 'custody_session_id');
    }

    public function discrepancies(): HasMany
    {
        return $this->hasMany(CustodyDiscrepancy::class, 'custody_session_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'custody_session_id');
    }
}
