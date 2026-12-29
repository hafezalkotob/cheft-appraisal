<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Forms\FormSchema;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class Field extends Record
{
    use SoftDeletes;

    public const TYPES = FormSchema::TYPES;

    protected $table = 'appraisal_fields';

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'options' => 'array', 'validation' => 'array'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $field): void {
            Validator::make($field->attributesToArray(), ['code' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/', Rule::notIn(FormSchema::RESERVED_KEYS)]])->validate();
            FormSchema::definition($field->attributesToArray());
            if ($field->exists && $field->isDirty('code')) {
                throw ValidationException::withMessages(['code' => __('appraisal::definitions.immutable_identity')]);
            }
        });
    }

    public function formFields(): HasMany
    {
        return $this->hasMany(FormField::class);
    }
}
