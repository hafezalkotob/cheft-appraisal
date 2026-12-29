<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Commission extends Record
{
    use FrozenDocument;

    protected $table = 'appraisal_commissions';

    protected function casts(): array
    {
        return ['sequence_no' => 'integer'];
    }

    protected function immutableStates(): array
    {
        return ['completed', 'cancelled'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $commission): void {
            if ($commission->isDirty(['case_id', 'run_id', 'sequence_no', 'created_by', 'chair_id', 'reason', 'source_decision_id'])) {
                throw new \LogicException('A commission mandate and selected chair are immutable.');
            }
        });
        self::deleting(function (self $commission): void {
            throw new \LogicException('A recorded commission cannot be deleted.');
        });
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function chair(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chair_id')->withTrashed();
    }

    public function sourceDecision(): BelongsTo
    {
        return $this->belongsTo(Decision::class, 'source_decision_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(CommissionMember::class, 'commission_id');
    }

    public function minutes(): HasMany
    {
        return $this->hasMany(CommissionMinutes::class, 'commission_id')->orderBy('version_no');
    }
}
