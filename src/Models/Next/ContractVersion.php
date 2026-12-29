<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\Ticket;
use App\Models\User;
use Cheft\Appraisal\Models\Next\Concerns\FrozenDocument;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ContractVersion extends Record
{
    use FrozenDocument;

    protected $table = 'appraisal_contract_versions';

    protected $attributes = ['state' => 'draft'];

    protected $hidden = ['content_digest'];

    protected function casts(): array
    {
        return ['version_no' => 'integer', 'terms_snapshot' => 'encrypted:array', 'offered_at' => 'immutable_datetime'];
    }

    protected function immutableStates(): array
    {
        return ['offered', 'signed', 'completed'];
    }

    protected function documentIsFrozen(): bool
    {
        return $this->getRawOriginal('offered_at') !== null
            || in_array($this->getRawOriginal('state'), $this->immutableStates(), true);
    }

    protected function mutableAfterFreeze(): array
    {
        return $this->getRawOriginal('offered_at') !== null ? ['state', 'updated_at'] : ['updated_at'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'run_id');
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'service_request_id');
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'certificate_id');
    }

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_version_id');
    }

    public function negotiationTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'negotiation_ticket_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(Signature::class, 'contract_id');
    }
}
