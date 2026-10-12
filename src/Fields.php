<?php

namespace Cheft\Appraisal;

use Illuminate\Http\Request;

final class Fields
{
    private static function definitions(): array
    {
        return [
            'identity' => ['label' => 'معرفی اثر', 'fields' => [
                'title' => ['نام اثر', 'text'], 'description' => ['شرح نام / معرفی اثر', 'textarea'],
                'school' => ['مکتب / دوره', 'text'], 'artist' => ['نام هنرمند', 'text'],
                'cultural_value' => ['ارزش فرهنگی تاریخی', 'select', ['unknown' => 'نمی‌دانم', 'movable' => 'منقول', 'immovable' => 'غیرمنقول', 'none' => 'ندارد']],
                'authenticity' => ['اصالت', 'select', ['unknown' => 'نامشخص', 'yes' => 'دارد', 'no' => 'ندارد']],
            ]],
            'material' => ['label' => 'جنس و رنگ', 'fields' => [
                'material_type' => ['نوع جنس', 'select', ['unknown' => 'نمی‌دانم', 'single' => 'تک‌ماده‌ای', 'mixed' => 'ترکیبی']],
                'dominant_material' => ['جنس غالب', 'text'], 'material_position' => ['موقعیت جنس / نام جنس', 'textarea'],
                'dominant_color' => ['رنگ غالب', 'text'], 'color_tendency' => ['مایل به', 'text'], 'other_colors' => ['سایر رنگ‌ها', 'text'],
            ]],
            'construction' => ['label' => 'ساخت و اندازه‌ها', 'fields' => [
                'technique' => ['تکنیک ساخت', 'text'], 'piece_count' => ['تعداد قطعات اثر', 'number'],
                'pieces' => ['قطعات شامل', 'textarea'], 'edition_count' => ['تعداد ادیشن اثر', 'number'],
                'weight' => ['وزن', 'decimal'], 'weight_unit' => ['واحد وزن', 'select', ['gram' => 'گرم', 'mithqal' => 'مثقال', 'kg' => 'کیلوگرم']],
                'length' => ['طول', 'decimal'], 'width' => ['عرض', 'decimal'], 'height' => ['ارتفاع', 'decimal'],
                'diameter' => ['قطر', 'decimal'], 'thickness' => ['ضخامت', 'decimal'], 'depth' => ['عمق', 'decimal'],
                'dimension_unit' => ['واحد اندازه‌گیری', 'select', ['cm' => 'سانتی‌متر', 'mm' => 'میلی‌متر', 'm' => 'متر']],
                'other_dimensions' => ['سایر ابعاد / شرح اندازه', 'text'], 'knot_density' => ['رج‌شمار', 'text'], 'knot_type' => ['نوع گره', 'text'],
            ]],
            'decoration' => ['label' => 'تزئینات', 'fields' => [
                'decoration' => ['تزئینات', 'select', ['unknown' => 'نمی‌دانم', 'plain' => 'ساده', 'decorated' => 'نقش‌دار']],
                'motif' => ['عنوان نقش (گیاهی، حیوانی، انسانی، کتیبه، هندسی و ...)', 'text'],
                'decoration_technique' => ['موقعیت و تکنیک تزئین', 'textarea'],
            ]],
            'history' => ['label' => 'سبک و پیشینه', 'fields' => [
                'style' => ['سبک', 'text'], 'function' => ['کاربری', 'text'],
                'origin_known' => ['محل ساخت', 'select', ['unknown' => 'نامعلوم', 'known' => 'معلوم']],
                'origin' => ['نام محل ساخت', 'text'], 'age' => ['قدمت', 'text'],
                'year_known' => ['سال ساخت', 'select', ['unknown' => 'مشخص نیست', 'known' => 'مشخص است']], 'year' => ['سال ساخت / نوع تقویم', 'text'],
                'provenance' => ['پیشینه اثر', 'textarea'],
                'collection_known' => ['تعلق به مجموعه', 'select', ['unknown' => 'نمی‌دانم', 'yes' => 'دارد', 'no' => 'ندارد']],
                'collection' => ['نام مجموعه', 'text'],
                'maker_known' => ['مشخصات سازنده / آفریننده', 'select', ['unknown' => 'مشخص نیست', 'known' => 'مشخص است']],
                'maker' => ['نام سازنده / آفریننده / هنرمند', 'text'],
            ]],
            'condition' => ['label' => 'کتیبه و وضعیت اثر', 'fields' => [
                'inscription_exists' => ['کتیبه یا نوشتار', 'select', ['unknown' => 'نمی‌دانم', 'yes' => 'دارد', 'no' => 'ندارد']],
                'inscription_location' => ['محل کتیبه / گونه خط / گونه زبان', 'text'], 'inscription_text' => ['متن کتیبه', 'textarea'],
                'health' => ['وضعیت اثر هنگام ثبت', 'select', ['unknown' => 'نمی‌دانم', 'healthy' => 'سالم', 'damaged' => 'ناسالم']],
                'completeness' => ['کامل بودن', 'select', ['unknown' => 'نمی‌دانم', 'complete' => 'کامل', 'incomplete' => 'ناقص']],
                'restoration' => ['وضعیت مرمت', 'select', ['unknown' => 'نمی‌دانم', 'restored' => 'مرمت‌شده', 'unrestored' => 'مرمت‌نشده']],
                'photo_reference' => ['شماره نگاتیو / اسلاید / فایل دیجیتال / میکروفیلم', 'text'], 'photographer' => ['نام عکاس', 'text'],
                'special_marks' => ['شرح ویژگی یا علائم خاص شیء', 'textarea'], 'bibliography' => ['کتاب‌شناسی', 'textarea'],
                'similar_works' => ['آثار مشابه در دیگر مجموعه‌ها / موزه‌ها', 'textarea'], 'notes' => ['سایر توضیحات', 'textarea'],
            ]],
        ];
    }

    public static function all(): array
    {
        $groups = self::definitions();

        foreach ($groups as $groupKey => &$group) {
            $group['label'] = __(
                'appraisal::fields.groups.'.$groupKey
            );

            foreach ($group['fields'] as $key => &$field) {
                $field[0] = __('appraisal::fields.labels.'.$key);

                if ($field[1] === 'select') {
                    foreach ($field[2] as $option => &$label) {
                        $label = __(
                            'appraisal::fields.options.'.$key.'.'.$option
                        );
                    }

                    unset($label);
                }
            }

            unset($field);
        }

        unset($group);

        return $groups;
    }

    public static function validate(Request $request, string $prefix = 'fields'): array
    {
        $rules = [$prefix => ['required', 'array']];
        foreach (self::all() as $group) {
            foreach ($group['fields'] as $key => $field) {
                $rules[$prefix.'.'.$key] = match ($field[1]) {
                    'select' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys($field[2]))],
                    'number' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                    'decimal' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
                    'textarea' => ['nullable', 'string', 'max:10000'],
                    default => ['nullable', 'string', 'max:255'],
                };
            }
        }
        $rules[$prefix.'.title'] = ['required', 'string', 'max:255'];
        $attributes = [];

        foreach (self::all() as $group) {
            foreach ($group['fields'] as $key => $field) {
                $attributes[$prefix.'.'.$key] = $field[0];
            }
        }

        $validated = $request->validate(
            $rules,
            [],
            $attributes
        )[$prefix];
        // Strip unknown keys even when the parent array passed validation.
        $allowed = array_merge(...array_values(array_map(fn ($g) => array_keys($g['fields']), self::all())));
        return array_intersect_key($validated, array_flip($allowed));
    }

    public static function display(string $key, mixed $value): string
    {
        foreach (self::all() as $group) {
            if (isset($group['fields'][$key])) {
                return (string) ($group['fields'][$key][2][$value ?? ''] ?? $value ?? '—');
            }
        }
        return (string) ($value ?? '—');
    }
}
