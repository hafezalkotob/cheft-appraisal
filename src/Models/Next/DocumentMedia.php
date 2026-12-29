<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Models\Media;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentMedia extends Record
{
    protected $table = 'appraisal_document_media';

    protected function casts(): array
    {
        return [
            'media_id' => 'integer',
            'submission_id' => 'integer',
            'report_id' => 'integer',
            'minutes_id' => 'integer',
            'contract_id' => 'integer',
            'custody_movement_id' => 'integer',
            'position' => 'integer',
        ];
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'media_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ApplicantSubmission::class, 'submission_id');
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

    public function custodyMovement(): BelongsTo
    {
        return $this->belongsTo(CustodyMovement::class, 'custody_movement_id');
    }
}
