<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * orders.promised_arrival_at was first created without its time zone. The
 * on-time-promise migration now creates it with one; this converts the
 * column on databases that already ran the first version (the app writes
 * UTC). On a fresh database the column is already right and nothing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = DB::scalar("
            select data_type from information_schema.columns
             where table_schema = current_schema() and table_name = 'orders' and column_name = 'promised_arrival_at'
        ");

        if ($type === 'timestamp without time zone') {
            DB::statement("alter table orders alter column promised_arrival_at type timestamptz using promised_arrival_at at time zone 'UTC'");
        }
    }

    public function down(): void
    {
        // The zone stays: going back to a naive timestamp would lose it.
    }
};
