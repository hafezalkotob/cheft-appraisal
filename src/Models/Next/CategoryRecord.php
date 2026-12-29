<?php

namespace Cheft\Appraisal\Models\Next;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CategoryRecord extends Record
{
    use SoftDeletes;

    protected $table = 'appraisal_categories';

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    protected function validateRecord(): void
    {
        if (! filled($this->slug)) {
            $base = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', mb_strtolower(trim((string) $this->name))), '-');
            $base = mb_substr($base !== '' ? $base : 'category', 0, 140);
            $this->slug = $base;
            $suffix = 2;
            while (self::withTrashed()->where('slug', $this->slug)->when($this->exists, fn ($query) => $query->whereKeyNot($this->id))->exists()) {
                $this->slug = $base.'-'.$suffix++;
            }
        }
        Validator::make($this->attributesToArray(), [
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:150', 'regex:/\A[\p{L}\p{N}][\p{L}\p{N}_-]*\z/u', Rule::unique('appraisal_categories', 'slug')->ignore($this->id)],
            'active' => ['required', 'boolean'],
        ])->validate();
    }

    public function forms(): BelongsToMany
    {
        return $this->belongsToMany(Form::class, 'appraisal_category_forms', 'category_id', 'form_id')->withPivot('scope')->withTimestamps();
    }

    public function activeForm(string $scope): ?Form
    {
        Validator::make(['scope' => $scope], ['scope' => ['required', Rule::in(Form::SCOPES)]])->validate();
        if (! $this->active || $this->trashed()) {
            return null;
        }

        return $this->forms()->wherePivot('scope', $scope)->where('appraisal_forms.scope', $scope)->where('appraisal_forms.active', true)->first();
    }

    public function experts(): HasMany
    {
        return $this->hasMany(CategoryExpert::class, 'category_id');
    }
}
