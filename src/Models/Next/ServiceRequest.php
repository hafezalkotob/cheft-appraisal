<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use LogicException;

class ServiceRequest extends Record
{
    protected $table = 'appraisal_service_requests';

    protected $attributes = ['state' => 'requested'];

    protected function validateRecord(): void
    {
        $this->requireValue('type', ['official', 'auction']);
        $this->requireValue('state', $this->type === 'official' ? ['requested', 'cancelled'] : ['requested', 'contracting', 'contract_completed', 'cancelled']);
        $persisted = $this->exists ? $this->newQueryWithoutScopes()->useWritePdo()->find($this->getRawOriginal('id')) : null;
        foreach (['artwork_id', 'origin_case_id', 'certificate_id', 'type', 'requested_by', 'request_key'] as $column) {
            if ($persisted && (string) $persisted->getRawOriginal($column) !== (string) $this->getAttribute($column)) {
                throw new LogicException('A service request keeps its original applicant, artwork, certificate and type.');
            }
        }
        if ($persisted?->fulfillment_run_id !== null && (int) $persisted->fulfillment_run_id !== (int) $this->fulfillment_run_id) {
            throw new LogicException('The service fulfillment execution can only be linked once.');
        }
        $case = CaseFile::findOrFail($this->origin_case_id);
        $certificate = Certificate::findOrFail($this->certificate_id);
        if ((int) $case->artwork_id !== (int) $this->artwork_id || (int) $certificate->case_id !== (int) $case->id
            || (int) $certificate->artwork_id !== (int) $this->artwork_id || (int) $this->requested_by !== (int) $case->user_id) {
            throw new InvalidArgumentException('A service request must match its originating applicant, artwork and certificate.');
        }
        if ($this->fulfillment_run_id !== null) {
            $run = WorkflowRun::findOrFail($this->fulfillment_run_id);
            if ((int) $run->case_id !== (int) $case->id || (int) $run->service_request_id !== (int) $this->id
                || ($this->type === 'official' && $run->kind !== 'followup')) {
                throw new InvalidArgumentException('The linked execution must fulfill this exact service request.');
            }
        }
    }

    protected function casts(): array
    {
        return [
            'artwork_id' => 'integer',
            'origin_case_id' => 'integer',
            'certificate_id' => 'integer',
            'requested_by' => 'integer',
            'followup_user_id' => 'integer',
            'fulfillment_run_id' => 'integer',
        ];
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class, 'artwork_id');
    }

    public function originCase(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'origin_case_id');
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'certificate_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function followupUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'followup_user_id');
    }

    public function fulfillmentRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'fulfillment_run_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class, 'service_request_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(ContractVersion::class, 'service_request_id')->orderBy('version_no');
    }
}
