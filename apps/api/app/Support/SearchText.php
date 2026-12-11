<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Forgiving search words, for customer search (QA TL-045).
 *
 * A customer types "shawarma", "crêpes" or "cheap eats"; the restaurant is
 * called "Shawar'Mama", the dish "Crêpe au chocolat" and the list entry
 * "cheap-eats". Plain "contains" missed all three. Here both sides are
 * brought to the same plain form first:
 *
 * - lower case, accents removed ("Crêpe" -> "crepe");
 * - apostrophes, hyphens and other punctuation dropped, and spaces ignored
 *   when comparing ("Shawar'Mama" -> "shawarmama");
 * - a final "s" taken off each typed word of four letters or more, so
 *   "crêpes" finds "crêpe" and "burgers" finds "burger".
 *
 * Every typed word must appear. The same rules are written once in SQL
 * (compactSql) for dish names, so the database does the filtering.
 */
final class SearchText
{
    /** Accented letters and their plain form, for SQL's translate(). */
    private const ACCENTED = 'àáâãäåçèéêëìíîïñòóôõöùúûüýÿÀÁÂÃÄÅÇÈÉÊËÌÍÎÏÑÒÓÔÕÖÙÚÛÜÝ';

    private const PLAIN = 'aaaaaaceeeeiiiinooooouuuuyyaaaaaaceeeeiiiinooooouuuuy';

    /** Lower case, no accents, letters and digits only, words split by one space. */
    public static function normalize(string $text): string
    {
        $ascii = Str::lower(Str::ascii($text));
        // "œ" and "æ" become two letters in Str::ascii already.
        $ascii = (string) preg_replace("/['’`]/u", '', $ascii);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    /** The same, with no spaces at all: what typed words are looked for in. */
    public static function compact(string $text): string
    {
        return str_replace(' ', '', self::normalize($text));
    }

    /**
     * The typed words to look for.
     *
     * @return list<string>
     */
    public static function words(string $term): array
    {
        $words = [];

        foreach (explode(' ', self::normalize($term)) as $word) {
            if ($word === '') {
                continue;
            }
            // "crepes" -> "crepe", "eats" -> "eat"; short words ("bus" is a
            // word on its own) are left alone.
            if (strlen($word) >= 4 && str_ends_with($word, 's')) {
                $word = substr($word, 0, -1);
            }
            $words[] = $word;
        }

        return array_values(array_unique($words));
    }

    /**
     * Whether every word appears somewhere in the haystack.
     *
     * @param  list<string>  $words
     */
    public static function matches(string $haystack, array $words): bool
    {
        if ($words === []) {
            return false;
        }

        $compact = self::compact($haystack);

        foreach ($words as $word) {
            if (! str_contains($compact, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * SQL giving the compact form of a text column (PostgreSQL).
     *
     * Upper-case accented letters are translated as well as lower-case ones,
     * because lower() leaves them alone on a database with the C collation.
     */
    public static function compactSql(string $expression): string
    {
        // "bœuf" -> "boeuf", as Str::ascii writes it.
        $ligatures = "replace(replace(replace(replace({$expression}, 'œ', 'oe'), 'Œ', 'oe'), 'æ', 'ae'), 'Æ', 'ae')";

        return "regexp_replace(lower(translate({$ligatures}, '".self::ACCENTED."', '".self::PLAIN."')), '[^a-z0-9]+', '', 'g')";
    }
}
