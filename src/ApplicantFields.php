<?php

namespace Cheft\Appraisal;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ApplicantFields
{
    private static function definitions(): array
    {
        return [
            'owner' => [
                'owner_first_name' => ['text', true],
                'owner_last_name' => ['text', true],
                'owner_mobile' => ['tel', true],
                'owner_email' => ['email', true],
                'owner_national_id' => ['text', false],
                'owner_city' => ['text', true],
                'preferred_contact' => [
                    'select',
                    false,
                    ['phone', 'sms', 'email'],
                ],
            ],

            'artwork' => [
                'title' => ['text', false],
                'artist' => ['text', false],
                'school' => ['text', false],
                'year' => ['text', false],
                'technique' => ['text', false],
                'dominant_material' => ['text', false],
                'other_dimensions' => ['text', true],
                'signature_location' => ['text', false],
            ],

            'history' => [
                'certificate_description' => ['textarea', true],
                'exhibition_history' => ['textarea', false],
                'bibliography' => ['textarea', false],
                'provenance' => ['textarea', true],
            ],

            'condition' => [
                'physical_condition' => [
                    'select',
                    true,
                    [
                        'healthy',
                        'restored',
                        'minor_damage',
                        'major_damage',
                    ],
                ],
            ],

            'sale' => [
                'offering_price' => ['money', true],
                'immediate_purchase_price' => ['money', false],
            ],

            'discovery' => [
                'discovery_method' => ['textarea', false],
            ],
        ];
    }

    public static function all(): array
    {
        $groups = [];

        foreach (self::definitions() as $groupKey => $definitions) {
            $fields = [];

            foreach ($definitions as $key => $definition) {
                $options = [];

                foreach ($definition[2] ?? [] as $option) {
                    $options[$option] = __(
                        'appraisal::applicant.options.'.$key.'.'.$option
                    );
                }

                $fields[$key] = [
                    'label' => __('appraisal::applicant.labels.'.$key),
                    'type' => $definition[0],
                    'required' => $definition[1],
                    'options' => $options,
                ];
            }

            $groups[$groupKey] = [
                'label' => __('appraisal::applicant.groups.'.$groupKey),
                'fields' => $fields,
            ];
        }

        return $groups;
    }

    public static function validate(
        Request $request,
        bool $submitting,
    ): array {

        $inputFields = $request->input('fields');

        if (is_array($inputFields)) {
            foreach ([
                'offering_price',
                'immediate_purchase_price',
            ] as $key) {
                $value = $inputFields[$key] ?? null;

                if (! is_string($value)) {
                    continue;
                }

                $value = trim(str_replace(
                    preg_split(
                        '//u',
                        '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',
                        -1,
                        PREG_SPLIT_NO_EMPTY
                    ),
                    str_split('01234567890123456789'),
                    $value
                ));

                if (preg_match(
                    '/\A(?:[0-9]+|[0-9]{1,3}(?:[,٬][0-9]{3})+)\z/',
                    $value
                )) {
                    $value = str_replace([',', '٬'], '', $value);
                }

                $inputFields[$key] = $value;
            }

            $request->merge([
                'fields' => $inputFields,
            ]);
        }

        $rules = [
            'fields' => ['required', 'array'],
        ];

        $attributes = [];
        $allowed = [];

        foreach (self::all() as $group) {
            foreach ($group['fields'] as $key => $field) {
                $name = 'fields.'.$key;

                $presence = $submitting && $field['required']
                    ? 'required'
                    : 'nullable';

                $rules[$name] = match ($field['type']) {
                    'select' => [
                        $presence,
                        'string',
                        Rule::in(array_keys($field['options'])),
                    ],

                    'email' => [
                        $presence,
                        'string',
                        'email',
                        'max:255',
                    ],

                    'tel' => [
                        $presence,
                        'string',
                        'max:30',
                    ],

                    'money' => [
                        $presence,
                        'integer',
                        'min:0',
                        'max:999999999999999',
                    ],

                    'textarea' => [
                        $presence,
                        'string',
                        'max:10000',
                    ],

                    default => [
                        $presence,
                        'string',
                        'max:255',
                    ],
                };

                $attributes[$name] = $field['label'];
                $allowed[] = $key;
            }
        }

        $validated = $request->validate(
            $rules,
            [],
            $attributes,
        );

        $fields = array_intersect_key(
            $validated['fields'],
            array_flip($allowed),
        );

        $fields['title'] = filled($fields['title'] ?? null)
            ? trim($fields['title'])
            : __('appraisal::applicant.untitled');

        return $fields;
    }

    public static function display(string $key, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        foreach (self::all() as $group) {
            if (! isset($group['fields'][$key])) {
                continue;
            }

            $field = $group['fields'][$key];

            return (string) (
                $field['options'][$value] ?? $value
            );
        }

        return (string) $value;
    }
}