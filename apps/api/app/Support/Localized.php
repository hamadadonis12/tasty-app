<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Text administrators write in both languages, chosen when it is shown
 * (audit NF-063): `name_en` / `name_fr` and the like. French readers get the
 * French column, falling back to English when it was left empty.
 */
final class Localized
{
    public static function pick(Model $model, string $field): string
    {
        $en = (string) $model->getAttribute($field.'_en');

        if (app()->getLocale() !== 'fr') {
            return $en;
        }

        $fr = (string) $model->getAttribute($field.'_fr');

        return $fr !== '' ? $fr : $en;
    }
}
