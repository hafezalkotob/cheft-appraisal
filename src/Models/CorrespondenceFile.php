<?php

namespace Cheft\Appraisal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CorrespondenceFile extends Model
{
    protected $table = 'appraisal_correspondence_files';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
        ];
    }

    public function correspondence(): BelongsTo
    {
        return $this->belongsTo(
            Correspondence::class,
            'correspondence_id'
        );
    }
}