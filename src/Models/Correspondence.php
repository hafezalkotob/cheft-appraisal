<?php

namespace Cheft\Appraisal\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Correspondence extends Model
{
    protected $table = 'appraisal_correspondences';

    protected $guarded = ['id'];

    public function appraisalCase(): BelongsTo
    {
        return $this->belongsTo(
            AppraisalCase::class,
            'case_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(
            CorrespondenceFile::class,
            'correspondence_id'
        )->orderBy('id');
    }
}