<?php

namespace Cheft\Appraisal\Models\Next;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class CategoryExpert extends Record
{
    protected $table = 'appraisal_category_experts';

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $expert): void {
            if ($expert->isDirty(['category_id', 'user_id', 'added_by'])) {
                throw ValidationException::withMessages(['category_id' => 'Create a new qualification instead of changing its identity.']);
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CategoryRecord::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
