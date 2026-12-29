<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Signature extends Record
{
    use AppendOnly;

    protected $table = 'appraisal_signatures';

    protected $hidden = ['content_digest', 'evidence'];

    protected function casts(): array
    {
        return ['capacity_snapshot' => 'encrypted:array', 'evidence' => 'encrypted:array', 'signed_at' => 'immutable_datetime'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ReportVersion::class, 'report_id');
    }

    public function minutes(): BelongsTo
    {
        return $this->belongsTo(CommissionMinutes::class, 'minutes_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(ContractVersion::class, 'contract_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(SignatureChallenge::class, 'challenge_id');
    }
}
