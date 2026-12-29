<?php

declare(strict_types=1);

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Artwork extends Record
{
    protected $table = 'appraisal_artworks';

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'active_custody_session_id' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CategoryRecord::class, 'category_id')->withTrashed();
    }

    public function cases(): HasMany
    {
        return $this->hasMany(CaseFile::class, 'artwork_id');
    }

    public function serviceRequests(): HasMany
    {
        return $this->hasMany(ServiceRequest::class, 'artwork_id');
    }

    public function custodySessions(): HasMany
    {
        return $this->hasMany(CustodySession::class, 'artwork_id');
    }

    public function activeCustodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'active_custody_session_id');
    }
}
