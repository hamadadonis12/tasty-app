<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Which module owns which table (tracker N-09, G-84, G-182).
 *
 * Read from the "Modules" table of docs/architecture/service-boundaries.md,
 * so the document and the architecture tests cannot disagree: giving a new
 * table an owner is one line in the document.
 */
final class ModuleTables
{
    public static function document(): string
    {
        return dirname(__DIR__, 4).'/docs/architecture/service-boundaries.md';
    }

    /** @return array<string, string> table => owning module */
    public static function owners(): array
    {
        $owners = [];

        foreach (explode("\n", (string) file_get_contents(self::document())) as $line) {
            // | **Module** | code | `table`, `table`, ... |
            if (preg_match('/^\| \*\*(\w+)\*\* \|[^|]*\| (.*) \|$/', $line, $row) !== 1) {
                continue;
            }

            preg_match_all('/`([a-z0-9_]+)`/', $row[2], $tables);
            foreach ($tables[1] as $table) {
                $owners[$table] = $row[1];
            }
        }

        return $owners;
    }
}
