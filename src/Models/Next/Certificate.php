<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Certificate extends Record
{
    use FrozenDocument;

    protected $table = 'appraisal_certificates';

    protected $attributes = ['status' => 'issued'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'result_snapshot' => 'encrypted:array', 'valuation_rial' => 'integer', 'issued_at' => 'immutable_datetime'];
    }

    protected function immutableStates(): array
    {
        return ['issued', 'superseded', 'revoked'];
    }

    protected function immutableStateColumn(): string
    {
        return 'status';
    }

    protected function documentIsFrozen(): bool
    {
        return $this->getRawOriginal('issued_at') !== null
            || in_array($this->getRawOriginal('status'), $this->immutableStates(), true);
    }

    protected function mutableAfterFreeze(): array
    {
        return ['status', 'updated_at'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class, 'artwork_id');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class, 'report_id');
    }

    public function minutes(): BelongsTo
    {
        return $this->belongsTo(CommissionMinutes::class, 'minutes_id');
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(ContractVersion::class, 'certificate_id');
    }
}
