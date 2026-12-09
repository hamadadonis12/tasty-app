<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Per-query statistics (audit NF-083).
 *
 * deploy/compose.yml loads pg_stat_statements into the server; this makes
 * its view available in the database. Skipped, with a note in the log, where
 * the account running migrations may not create extensions (a managed
 * database where it is switched on from the provider's console instead).
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            DB::transaction(fn () => DB::statement('create extension if not exists pg_stat_statements'));
        } catch (Throwable $e) {
            Log::warning('pg_stat_statements could not be enabled; query statistics are not available.', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // Left in place: dropping it would only lose the statistics.
    }
};
