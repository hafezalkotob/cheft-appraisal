<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Charge extends Record
{
    protected $table = 'appraisal_charges';

    protected $hidden = ['checkout_key'];

    protected function validateRecord(): void
    {
        if ($this->exists && $this->isDirty(['case_id', 'run_id', 'source_instance_id', 'submission_id', 'visit_quote_id', 'type', 'payer_id', 'amount_rial', 'tariff_snapshot', 'checkout_key'])) {
            throw new \DomainException('The recorded service charge and tariff are immutable.');
        }
        if ($this->exists && $this->isDirty('settled_order_id') && ($this->getRawOriginal('settled_order_id') !== null
            || $this->newQueryWithoutScopes()->whereKey($this->id)->value('settled_order_id') !== null)) {
            throw new \DomainException('A charge may be settled by only one recorded order.');
        }
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new \DomainException('Service charge history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['amount_rial' => 'integer', 'tariff_snapshot' => 'array'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function sourceInstance(): BelongsTo
    {
        return $this->belongsTo(StepInstance::class, 'source_instance_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ApplicantSubmission::class, 'submission_id');
    }

    public function visitQuote(): BelongsTo
    {
        return $this->belongsTo(VisitQuote::class, 'visit_quote_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id')->withTrashed();
    }

    public function settledOrder(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'settled_order_id')->withTrashed();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(ChargeOrder::class, 'charge_id');
    }
}
