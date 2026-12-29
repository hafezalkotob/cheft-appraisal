<?php

namespace Cheft\Appraisal\Models\Next;

use Cheft\Appraisal\Forms\FormSchema;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FormField extends Record
{
    protected $table = 'appraisal_form_fields';

    protected function casts(): array
    {
        return ['required' => 'boolean', 'position' => 'integer', 'presentation' => 'array'];
    }

    protected static function booted(): void
    {
        self::saving(function (self $field): void {
            FormSchema::rows([$field->only(['field_id', 'required', 'position', 'presentation'])]);
        });
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class)->withTrashed();
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(Field::class)->withTrashed();
    }
}
