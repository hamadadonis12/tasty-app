<?php

declare(strict_types=1);

namespace App\Infrastructure\Translation;

use Illuminate\Translation\FileLoader;

/**
 * Lingala and Kikongo, laid over French.
 *
 * Laravel's fallback locale applies to grouped translation files only. A JSON
 * key missing from ln.json does not fall back to fr.json; it goes straight to
 * the key itself, which is English. So a Lingala speaker was shown every
 * not-yet-translated message in English rather than in the French they also
 * read. This loads fr.json underneath ln.json and kg.json, so a Lingala
 * sentence wins where there is one and French fills every gap.
 */
final class FallbackJsonLoader extends FileLoader
{
    /** @var array<string, string> */
    private const LAYERED_OVER = ['ln' => 'fr', 'sw' => 'fr', 'lua' => 'fr', 'kg' => 'fr'];

    public function load($locale, $group, $namespace = null)
    {
        $lines = parent::load($locale, $group, $namespace);

        if ($group === '*' && $namespace === '*' && isset(self::LAYERED_OVER[$locale])) {
            return array_merge(parent::load(self::LAYERED_OVER[$locale], '*', '*'), $lines);
        }

        return $lines;
    }
}
