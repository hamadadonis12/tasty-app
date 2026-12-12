<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The demand map for drivers (enterprise gaps B2) counts deliveries started
 * in recent hours, and in the same hour of the last four weeks. An index on
 * when each delivery started keeps that from reading the whole table. Built
 * concurrently so deliveries stay writable meanwhile; a re-run after a failed
 * build first drops the INVALID index it left behind.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $invalid = DB::selectOne(<<<'SQL'
            select 1 as present
            from pg_index i
            join pg_class c on c.oid = i.indexrelid
            join pg_namespace n on n.oid = c.relnamespace
            where c.relname = 'deliveries_created_at' and n.nspname = current_schema() and not i.indisvalid
            SQL);

        if ($invalid !== null) {
            DB::statement('drop index concurrently if exists deliveries_created_at');
        }

        DB::statement('create index concurrently if not exists deliveries_created_at on deliveries (created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists deliveries_created_at');
    }
};
