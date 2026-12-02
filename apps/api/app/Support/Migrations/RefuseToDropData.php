<?php

declare(strict_types=1);

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * A rollback that would delete business records refuses instead (audit NF-049).
 *
 * Several migrations rolled back by dropping their table outright, and the
 * newest batch included payments: an ordinary `migrate:rollback` after a bad
 * deploy deleted every payment and its provider history. A rollback is meant
 * to undo a schema change, not to erase money. If any listed table holds
 * rows, the rollback stops and says what it found; an empty table is dropped
 * as before.
 */
final class RefuseToDropData
{
    public static function unlessEmpty(string ...$tables): void
    {
        $found = [];

        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                $found[] = $table;
            }
        }

        if ($found !== []) {
            throw new RuntimeException(
                'Rolling back would delete the records in: '.implode(', ', $found).'. '
                .'This migration refuses. Back the data up and remove it by hand if a rollback is truly needed.'
            );
        }
    }
}
