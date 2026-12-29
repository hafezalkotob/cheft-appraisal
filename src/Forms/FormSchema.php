<?php

namespace Cheft\Appraisal\Forms;

use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\FormField;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Declarative, bounded form data. Never turns stored rule text into executable validation. */
final class FormSchema
{
    public const TYPES = ['text', 'textarea', 'number', 'money', 'select', 'date', 'radio', 'checkbox', 'switch', 'multiselect', 'separator', 'image'];

    public const RESERVED_KEYS = ['title', 'capacity', 'declared_price_known', 'declared_value_rial', 'valuation', 'valuation_rial', 'contract', 'ownership'];

    public static function definition(array $data): array
    {
        $validated = Validator::make($data, [
            'label' => ['required', 'string', 'max:200'],
            'type' => ['required', Rule::in(self::TYPES)],
            'unit' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:10000'],
            'active' => ['sometimes', 'boolean'],
            'options' => ['nullable', 'array', 'max:100'],
            'options.*' => ['array:key,label'],
            'options.*.key' => ['required', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/', 'distinct:strict'],
            'options.*.label' => ['required', 'string', 'max:200'],
            'validation' => ['nullable', 'array:min,max,max_length'],
            'validation.min' => ['nullable', 'numeric', 'between:-1000000000000,1000000000000'],
            'validation.max' => ['nullable', 'numeric', 'between:-1000000000000,1000000000000'],
            'validation.max_length' => ['nullable', 'integer', 'between:1,10000'],
        ])->validate();
        $validated['options'] = array_values($validated['options'] ?? []);
        $validated['validation'] = array_filter($validated['validation'] ?? [], fn ($value) => $value !== null && $value !== '');
        $validated['description'] = $validated['description'] ?? null;
        $validated['unit'] = $validated['unit'] ?? null;
        $validated['active'] = (bool) ($validated['active'] ?? true);
        $choice = in_array($validated['type'], ['select', 'radio', 'multiselect'], true);
        if ($choice && $validated['options'] === []) {
            self::reject('options', 'options_required');
        }
        if (! $choice && $validated['options'] !== []) {
            self::reject('options', 'options_not_supported');
        }
        $rules = $validated['validation'];
        if (isset($rules['min'], $rules['max']) && (float) $rules['min'] > (float) $rules['max']) {
            self::reject('validation.max', 'invalid_range');
        }
        if ((! in_array($validated['type'], ['number', 'money'], true) && array_intersect(['min', 'max'], array_keys($rules)))
            || (! in_array($validated['type'], ['text', 'textarea'], true) && isset($rules['max_length']))) {
            self::reject('validation', 'unsupported_validation');
        }
        if ($validated['type'] === 'money' && ((isset($rules['min']) && (float) $rules['min'] < 0)
            || (isset($rules['max']) && (float) $rules['max'] < 0))) {
            self::reject('validation', 'invalid_money');
        }

        return $validated;
    }

    public static function rows(array $rows): array
    {
        $validated = Validator::make(['fields' => $rows], [
            'fields' => ['present', 'array', 'max:100'],
            'fields.*' => ['array:field_id,required,position,presentation'],
            'fields.*.field_id' => ['required', 'integer', 'min:1', 'distinct'],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.position' => ['required', 'integer', 'between:0,10000'],
            'fields.*.presentation' => ['nullable', 'array:help,placeholder'],
            'fields.*.presentation.help' => ['nullable', 'string', 'max:1000'],
            'fields.*.presentation.placeholder' => ['nullable', 'string', 'max:200'],
        ])->validate();

        return $validated['fields'];
    }

    /** Current definitions are read for editable forms; saved answers own their metadata. */
    public static function forForm(Form $form): array
    {
        return [
            'form_id' => (int) $form->id,
            'scope' => $form->scope,
            'fields' => $form->fields()->with('field')->get()->filter(fn (FormField $row): bool => $row->field !== null && ! $row->field->trashed() && $row->field->active)
                ->map(function (FormField $row) use ($form): array {
                    $field = $row->field;
                    $definition = self::definition($field->attributesToArray());
                    if (! preg_match('/\A[a-z][a-z0-9_]*\z/', $field->code) || in_array($field->code, self::RESERVED_KEYS, true)) {
                        self::reject('field_id', 'invalid_form');
                    }
                    if ($field->type === 'image' && $form->scope !== 'applicant') {
                        self::reject('field_id', 'image_applicant_scope');
                    }

                    return [
                        'field_id' => (int) $field->id,
                        'input_key' => $field->code,
                        'label' => $definition['label'],
                        'type' => $definition['type'],
                        'unit' => $definition['unit'],
                        'description' => $definition['description'],
                        'options' => $definition['options'],
                        'validation' => $definition['validation'],
                        'required' => (bool) $row->required,
                        'position' => (int) $row->position,
                        'presentation' => $row->presentation ?? [],
                    ];
                })->values()->all(),
        ];
    }

    public static function token(array $schema): string
    {
        return hash('sha256', json_encode(self::canonical($schema), JSON_THROW_ON_ERROR));
    }

    /** Partial drafts may omit required values; provided values always retain their declared type. */
    public function answers(array $schema, array $values, bool $complete = true): array
    {
        $rules = [];
        $labels = [];
        $allowed = [];
        foreach ($schema['fields'] ?? [] as $field) {
            self::definition($field);
            $key = $field['input_key'];
            if ($field['type'] === 'separator') {
                continue;
            }
            $allowed[] = $key;
            $labels['answers.'.$key] = $field['label'];
            $required = $complete && ($field['required'] ?? false);
            $base = [$required ? 'required' : 'nullable'];
            $limits = $field['validation'] ?? [];
            $keys = array_column($field['options'] ?? [], 'key');
            $typeRules = match ($field['type']) {
                'text', 'textarea' => ['string', 'max:'.($limits['max_length'] ?? 10000)],
                'number' => ['numeric', 'between:'.($limits['min'] ?? -1000000000000).','.($limits['max'] ?? 1000000000000)],
                'money' => ['integer', 'between:'.($limits['min'] ?? 0).','.($limits['max'] ?? 1000000000000)],
                'date' => ['date_format:Y-m-d'],
                'checkbox', 'switch' => ['boolean'],
                'select', 'radio' => ['string', Rule::in($keys)],
                'multiselect' => ['array', 'max:100'],
                'image' => ['integer', 'min:1'],
            };
            $rules['answers.'.$key] = [...$base, ...$typeRules];
            if ($field['type'] === 'multiselect') {
                $rules['answers.'.$key.'.*'] = ['required', 'string', 'distinct:strict', Rule::in($keys)];
            }
        }
        if (array_diff(array_keys($values), $allowed)) {
            self::reject('answers', 'unknown_answers');
        }
        $data = Validator::make(['answers' => $values], $rules, [], $labels)->validate()['answers'] ?? [];
        foreach ($schema['fields'] ?? [] as $field) {
            $key = $field['input_key'];
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                $data[$key] = match ($field['type']) {
                    'checkbox', 'switch' => (bool) $data[$key],
                    'money', 'image' => (int) $data[$key],
                    'number' => (float) $data[$key],
                    default => $data[$key],
                };
            }
        }

        return $data;
    }

    private static function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonical($value);
            }
        }

        return $data;
    }

    private static function reject(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => __('appraisal::definitions.'.$message)]);
    }
}
