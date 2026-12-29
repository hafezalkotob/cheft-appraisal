<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CommissionMember extends Record
{
    protected $table = 'appraisal_commission_members';

    protected function casts(): array
    {
        return [];
    }

    protected static function booted(): void
    {
        self::creating(function (self $member): void {
            $commission = Commission::findOrFail($member->commission_id);
            if (in_array($commission->state, ['completed', 'cancelled'], true) || $commission->minutes()->where('state', 'signed')->exists()) {
                throw new \LogicException('Final commission membership is immutable.');
            }
        });
        self::updating(function (self $member): void {
            $persisted = self::findOrFail($member->getKey());
            $commission = Commission::findOrFail($persisted->commission_id);
            if ($member->isDirty(['commission_id', 'user_id', 'source_report_id'])
                || in_array($commission->state, ['completed', 'cancelled'], true)
                || $commission->minutes()->where('state', 'signed')->exists()) {
                throw new \LogicException('Commission membership and finalized opinions are immutable.');
            }
        });
        self::deleting(function (self $member): void {
            throw new \LogicException('Recorded commission membership cannot be deleted.');
        });
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'commission_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function sourceReport(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class, 'source_report_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
