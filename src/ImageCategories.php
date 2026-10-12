<?php

namespace Cheft\Appraisal;

final class ImageCategories
{
    public static function keys(): array
    {
        return [
            'front',
            'back',
            'signature',
            'detail',
            'framed',
            'damage',
        ];
    }

    public static function required(): array
    {
        return [
            'front',
            'back',
            'detail',
        ];
    }

    public static function all(): array
    {
        $categories = [];

        foreach (self::keys() as $key) {
            $categories[$key] = __(
                'appraisal::images.categories.'.$key
            );
        }

        return $categories;
    }

    public static function label(?string $category): string
    {
        return self::all()[$category]
            ?? __('appraisal::images.unclassified');
    }
}