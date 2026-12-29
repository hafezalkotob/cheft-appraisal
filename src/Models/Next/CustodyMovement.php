<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class CustodyMovement extends Record
{
    use AppendOnly;

    protected $table = 'appraisal_custody_movements';

    protected function validateRecord(): void
    {
        if ($this->release_authorization_id !== null
            && (int) ReleaseAuthorization::findOrFail($this->release_authorization_id)->custody_session_id !== (int) $this->custody_session_id) {
            throw new InvalidArgumentException('The release authorization belongs to another custody session.');
        }

        if ($this->related_movement_id !== null) {
            if ($this->getKey() !== null && (int) $this->related_movement_id === (int) $this->getKey()) {
                throw new InvalidArgumentException('A custody movement cannot refer to itself.');
            }

            if ((int) self::findOrFail($this->related_movement_id)->custody_session_id !== (int) $this->custody_session_id) {
                throw new InvalidArgumentException('The related movement belongs to another custody session.');
            }
        }
    }

    protected function casts(): array
    {
        return [
            'custody_session_id' => 'integer',
            'release_authorization_id' => 'integer',
            'related_movement_id' => 'integer',
            'giver_snapshot' => 'array',
            'receiver_snapshot' => 'array',
            'receiver_confirmation' => 'array',
            'condition_snapshot' => 'array',
            'occurred_at' => 'immutable_datetime',
            'recorded_by' => 'integer',
        ];
    }

    public function custodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function releaseAuthorization(): BelongsTo
    {
        return $this->belongsTo(ReleaseAuthorization::class, 'release_authorization_id');
    }

    public function relatedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_movement_id');
    }

    public function relatedMovements(): HasMany
    {
        return $this->hasMany(self::class, 'related_movement_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function discrepancies(): HasMany
    {
        return $this->hasMany(CustodyDiscrepancy::class, 'movement_id');
    }

    public function documentMedia(): HasMany
    {
        return $this->hasMany(DocumentMedia::class, 'custody_movement_id')->orderBy('position')->orderBy('id');
    }
}
