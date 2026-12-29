<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Visit extends Record
{
    protected $table = 'appraisal_visits';

    protected function casts(): array
    {
        return ['sequence_no' => 'integer', 'scheduled_at' => 'immutable_datetime', 'performed_at' => 'immutable_datetime'];
    }

    public function mission(): BelongsTo
    {
        return $this->belongsTo(ReviewMission::class, 'mission_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinator_id')->withTrashed();
    }

    public function custodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(VisitQuote::class, 'visit_id')->orderBy('version_no');
    }
}
