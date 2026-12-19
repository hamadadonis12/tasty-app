<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Text administrators write for everyone, chosen when it is shown (audit
 * NF-063): `name_en`, `name_fr`, and for the other languages of the apps
 * `name_ln`, `name_sw` and `name_lua`.
 *
 * A Lingala, Swahili or Tshiluba reader gets their own column; where it was
 * left empty they get French, as for every sentence with no translation of
 * its own (SetLocale, lang/README.md), and English only when French is empty
 * too. French and Kikongo readers get French, then English. Everyone else
 * gets English.
 */
final class Localized
{
    /** The languages with columns of their own beside English and French. */
    public const MORE = ['ln', 'sw', 'lua'];

    /** Readers who are given the French column when their own is empty. */
    private const FRENCH_READERS = ['fr', 'ln', 'sw', 'lua', 'kg'];

    public static function pick(Model $model, string $field): string
    {
        return self::fromValues(fn (string $column): string => (string) $model->getAttribute($column), $field, app()->getLocale());
    }

    /**
     * The same choice for a row read without a model, or for a language that
     * is not the request's (a push rendered for one phone).
     *
     * @param  array<string, mixed>|Model  $row
     */
    public static function text(array|Model $row, string $field, string $locale): string
    {
        $read = $row instanceof Model
            ? fn (string $column): string => (string) $row->getAttribute($column)
            : fn (string $column): string => (string) ($row[$column] ?? '');

        return self::fromValues($read, $field, $locale);
    }

    /**
     * Validation rules for the optional `*_ln`, `*_sw` and `*_lua` copies
     * of the given fields.
     *
     * @param  array<string, int>  $fields  field => max length
     * @return array<string, list<string>>
     */
    public static function rules(array $fields): array
    {
        $rules = [];
        foreach ($fields as $field => $max) {
            foreach (self::MORE as $language) {
                $rules["{$field}_{$language}"] = ['sometimes', 'nullable', 'string', "max:{$max}"];
            }
        }

        return $rules;
    }

    /**
     * The `*_ln`, `*_sw` and `*_lua` values a request sent, trimmed, empty
     * as null, ready to store.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<string>  $fields
     * @return array<string, string|null>
     */
    public static function values(array $validated, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            foreach (self::MORE as $language) {
                $key = "{$field}_{$language}";
                if (array_key_exists($key, $validated)) {
                    $text = trim((string) $validated[$key]);
                    $values[$key] = $text === '' ? null : $text;
                }
            }
        }

        return $values;
    }

    /**
     * The `*_ln`, `*_sw` and `*_lua` columns of a model, for an admin answer.
     *
     * @param  list<string>  $fields
     * @return array<string, string|null>
     */
    public static function present(Model $model, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            foreach (self::MORE as $language) {
                $value = $model->getAttribute("{$field}_{$language}");
                $out["{$field}_{$language}"] = $value === null ? null : (string) $value;
            }
        }

        return $out;
    }

    /** @param \Closure(string): string $read */
    private static function fromValues(\Closure $read, string $field, string $locale): string
    {
        $locale = strtolower(substr($locale, 0, 3) === 'lua' ? 'lua' : substr($locale, 0, 2));
        $en = $read($field.'_en');

        if (in_array($locale, self::MORE, true)) {
            $own = $read("{$field}_{$locale}");
            if ($own !== '') {
                return $own;
            }
        }

        if (! in_array($locale, self::FRENCH_READERS, true)) {
            return $en;
        }

        $fr = $read($field.'_fr');

        return $fr !== '' ? $fr : $en;
    }
}
