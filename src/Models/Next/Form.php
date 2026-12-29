<?php

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class Form extends Record
{
    use SoftDeletes;

    public const SCOPES = ['applicant', 'expert'];

    protected $table = 'appraisal_forms';

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $form): void {
            Validator::make($form->attributesToArray(), [
                'scope' => ['required', Rule::in(self::SCOPES)],
                'code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/'],
                'title' => ['required', 'string', 'max:200'],
                'description' => ['nullable', 'string', 'max:10000'],
                'active' => ['required', 'boolean'],
            ])->validate();
            if ($form->exists && $form->isDirty(['scope', 'code'])) {
                throw ValidationException::withMessages(['scope' => __('appraisal::definitions.immutable_identity')]);
            }
        });
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(CategoryRecord::class, 'appraisal_category_forms', 'form_id', 'category_id')->withPivot('scope')->withTimestamps();
    }

    public function fields(): HasMany
    {
        return $this->hasMany(FormField::class)->orderBy('position')->orderBy('id');
    }
}
