<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Text administrators write in both languages, chosen when it is shown
 * (audit NF-063): `name_en` / `name_fr` and the like. French readers get the
 * French column, falling back to English when it was left empty. Lingala and
 * Kikongo readers get the French column too, as they get French for every
 * sentence with no translation of its own (SetLocale, lang/README.md).
 */
final class Localized
{
    /** Readers who are given the French column. */
    private const FRENCH_READERS = ['fr', 'ln', 'kg'];

    public static function pick(Model $model, string $field): string
    {
        $en = (string) $model->getAttribute($field.'_en');

        if (! in_array(app()->getLocale(), self::FRENCH_READERS, true)) {
            return $en;
        }

        $fr = (string) $model->getAttribute($field.'_fr');

        return $fr !== '' ? $fr : $en;
    }
}
