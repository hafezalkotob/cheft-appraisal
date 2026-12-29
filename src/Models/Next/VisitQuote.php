<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class VisitQuote extends Record
{
    protected $table = 'appraisal_visit_quotes';

    protected function validateRecord(): void
    {
        if ($this->exists && $this->isDirty(['visit_id', 'version_no', 'base_rial', 'adjustments', 'total_rial', 'billing_kind', 'terms', 'created_by'])) {
            throw new \DomainException('An offered visit quote is immutable; create a new version.');
        }
        if ($this->exists && $this->isDirty(['accepted_by', 'accepted_at']) && ($this->getRawOriginal('accepted_at') !== null
            || $this->newQueryWithoutScopes()->whereKey($this->id)->value('accepted_at') !== null)) {
            throw new \DomainException('Recorded quote acceptance is immutable.');
        }
        if (($this->accepted_by === null) !== ($this->accepted_at === null)) {
            throw new \DomainException('Quote acceptance requires both the person and time.');
        }
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new \DomainException('Offered quote history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'base_rial' => 'integer', 'adjustments' => 'array', 'total_rial' => 'integer', 'accepted_at' => 'immutable_datetime'];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by')->withTrashed();
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class, 'visit_quote_id');
    }
}
