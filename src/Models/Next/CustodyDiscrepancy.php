<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustodyDiscrepancy extends Record
{
    protected $table = 'appraisal_custody_discrepancies';

    protected function casts(): array
    {
        return [
            'custody_session_id' => 'integer',
            'movement_id' => 'integer',
            'opened_by' => 'integer',
            'assigned_to' => 'integer',
            'resolved_by' => 'integer',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function custodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(CustodyMovement::class, 'movement_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
