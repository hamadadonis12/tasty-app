<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Writing CSV files that are safe to open in a spreadsheet (review L10).
 *
 * Excel, LibreOffice and Google Sheets run a cell that starts with = + - @
 * (or a tab or carriage return before one) as a formula. A restaurant named
 * "=HYPERLINK(...)" on the public application form would have run in the
 * spreadsheet of every admin or owner who opened its statement. Such a cell
 * gets a leading apostrophe, which spreadsheets show as plain text.
 *
 * Numbers are left alone: -1500 is an amount, not a formula, and must stay a
 * number in the spreadsheet.
 *
 * Every CSV the API writes goes through here.
 */
final class Csv
{
    /** @param  resource  $handle */
    public static function row($handle, array $cells): void
    {
        fputcsv($handle, array_map(self::cell(...), $cells), escape: '\\');
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
