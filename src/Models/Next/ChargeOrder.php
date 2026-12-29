<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\PaymentOrder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ChargeOrder extends Record
{
    protected function validateRecord(): void
    {
        if ($this->exists && $this->isDirty(['charge_id', 'payment_order_id', 'linked_at'])) {
            throw new \DomainException('The recorded payment link is immutable.');
        }
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new \DomainException('Payment link history cannot be deleted.'));
    }

    protected $table = 'appraisal_charge_orders';

    protected function casts(): array
    {
        return ['linked_at' => 'immutable_datetime'];
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(Charge::class, 'charge_id');
    }

    public function paymentOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'payment_order_id')->withTrashed();
    }
}
