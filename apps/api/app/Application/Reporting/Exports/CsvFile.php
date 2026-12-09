<?php

declare(strict_types=1);

namespace App\Application\Reporting\Exports;

/**
 * A spreadsheet-friendly CSV, written row by row (tracker G-129).
 *
 * - UTF-8 with a byte order mark, so Excel shows "Mbuyi Kabengélé" and not
 *   "MbuyiÂ KabengÃ©lÃ©".
 * - Comma or semicolon between columns: French Excel expects semicolons,
 *   and its decimal mark is then a comma, so amounts are written to match.
 * - Text that a spreadsheet would run as a formula (starting with =, +, -,
 *
 *   @, a tab or a carriage return) gets a leading apostrophe. A customer
 *   named "=HYPERLINK(...)" must not become a link in an administrator's
 *   spreadsheet (CSV / formula injection, OWASP).
 * - Nothing is held in memory: each row goes straight to the output.
 */
final class CsvFile
{
    public const BOM = "\xEF\xBB\xBF";

    /** @var resource */
    private $out;

    /**
     * @param  resource|null  $stream  php://output when null
     */
    public function __construct(private readonly string $separator = ',', $stream = null)
    {
        $this->out = $stream ?? fopen('php://output', 'wb');
        fwrite($this->out, self::BOM);
    }

    public static function separatorFor(?string $choice): string
    {
        return $choice === 'semicolon' ? ';' : ',';
    }

    /**
     * @param  list<string|int|float|bool|null>  $cells
     */
    public function row(array $cells): void
    {
        fputcsv($this->out, array_map(fn ($cell): string => $this->cell($cell), $cells), $this->separator, '"', '', "\r\n");
    }

    /** An amount in minor units, as a plain number in the file's decimal style. */
    public function money(?int $minor): string
    {
        if ($minor === null) {
            return '';
        }

        $text = number_format($minor / 100, 2, '.', '');

        return $this->separator === ';' ? str_replace('.', ',', $text) : $text;
    }

    public function flush(): void
    {
        fflush($this->out);
        if (function_exists('ob_get_level') && ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }

    private function cell(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? __('Yes') : __('No');
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return self::neutralise($value);
    }

    /** Text a spreadsheet would treat as a formula, made plain text. */
    public static function neutralise(string $text): string
    {
        // Line breaks inside a cell are kept (quoted); other control
        // characters are dropped.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);

        // A phone number ("+243891234567") is a plus and digits only: no
        // formula can be made of that, and an apostrophe in front of every
        // phone made the column useless (review L2).
        if (preg_match('/^\+\d{6,15}$/', $text) === 1) {
            return $text;
        }

        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        // A formula after leading spaces is still run by some spreadsheets.
        $trimmed = ltrim($text, " \n");
        if ($trimmed !== $text && $trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'".$text;
        }

        return $text;
    }
}
