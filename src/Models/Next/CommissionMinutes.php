<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class CommissionMinutes extends Record
{
    use FrozenDocument;

    protected $table = 'appraisal_commission_minutes';

    protected $attributes = ['state' => 'draft'];

    protected $hidden = ['content_digest'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'valuation_rial' => 'integer', 'member_snapshot' => 'encrypted:array', 'signed_at' => 'immutable_datetime'];
    }

    protected function immutableStates(): array
    {
        return ['signed'];
    }

    protected function documentIsFrozen(): bool
    {
        return $this->getRawOriginal('signed_at') !== null
            || in_array($this->getRawOriginal('state'), $this->immutableStates(), true);
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'commission_id');
    }

    public function signature(): HasOne
    {
        return $this->hasOne(Signature::class, 'minutes_id');
    }
}
