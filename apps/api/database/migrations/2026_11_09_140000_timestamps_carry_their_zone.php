<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Every timestamp knows it is UTC.
 *
 * Laravel's default columns are `timestamp without time zone`: a wall-clock
 * reading with no zone attached. The application writes UTC and pins its own
 * sessions to UTC, so the values were right - but only as long as everything
 * reading them did the same. A report run from psql on a server set to its
 * local zone, a BI tool, a second service, or a session that forgot to pin the
 * zone would read 10:00 as ten o'clock local time, an hour or several out,
 * and nothing in the data could say which was meant.
 *
 * timestamptz stores the instant. The conversion runs with the session zone
 * set to UTC, which is what the existing values mean, and without a USING
 * clause - on PostgreSQL 12 and later that combination changes only the
 * catalogue, so no table is rewritten and nothing is locked for long.
 *
 * New tables should use timestampsTz() and timestampTz(); SchemaRulesTest
 * fails if a naive timestamp column appears again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local timezone = 'UTC'");

        foreach ($this->columns('timestamp without time zone') as $column) {
            DB::statement(sprintf(
                'alter table "%s" alter column "%s" type timestamp(%d) with time zone',
                $column->table_name, $column->column_name, $column->datetime_precision,
            ));
        }
    }

    public function down(): void
    {
        DB::statement("set local timezone = 'UTC'");

        foreach ($this->columns('timestamp with time zone') as $column) {
            DB::statement(sprintf(
                'alter table "%s" alter column "%s" type timestamp(%d) without time zone',
                $column->table_name, $column->column_name, $column->datetime_precision,
            ));
        }
    }

    private function columns(string $type): array
    {
        return DB::select(
            'select table_name, column_name, coalesce(datetime_precision, 6) as datetime_precision
               from information_schema.columns
              where table_schema = current_schema() and data_type = ?
              order by table_name, column_name',
            [$type],
        );
    }
};
