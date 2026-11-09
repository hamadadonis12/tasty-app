<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Position history, partitioned by day.
 *
 * Every online driver reports a position about every 45 seconds, and each one
 * was a new row in driver_locations, kept forever: a thousand drivers on an
 * eight-hour shift is over half a million rows a day. Deleting old rows one by
 * one does not keep up - it bloats the table and the vacuum behind it.
 *
 * The table is split in two:
 *
 *   - driver_locations keeps one row per driver: where they are now. Each
 *     report updates it in place. drivers.current_location_id still points at
 *     it, so dispatch, eligibility, ranking and every response that reads
 *     `currentLocation` are untouched.
 *
 *   - driver_location_history receives every report, partitioned by the day
 *     it was recorded. Retention drops a whole day's partition at once, which
 *     is instant and leaves nothing to vacuum. LocationPartitions keeps the
 *     next days created and the expired ones dropped, daily.
 *
 * A DEFAULT partition catches a fix dated outside every partition - a phone
 * with its clock set to 1970 - so a bad clock costs a misfiled row, never a
 * failed report.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("set local timezone = 'UTC'");

        DB::statement('
            create table driver_location_history (
                id bigint generated always as identity,
                driver_id bigint not null references drivers(id) on delete cascade,
                lat numeric(9, 6) not null,
                lng numeric(9, 6) not null,
                h3_cell char(15) not null,
                accuracy_m smallint,
                recorded_at timestamptz(0) not null,
                created_at timestamptz(0) not null default now(),
                primary key (id, recorded_at)
            ) partition by range (recorded_at)
        ');

        DB::statement('create index driver_location_history_driver_recorded on driver_location_history (driver_id, recorded_at)');
        DB::statement('create table driver_location_history_default partition of driver_location_history default');

        // A partition for every day that has data, and the days ahead.
        $earliest = DB::table('driver_locations')->min('recorded_at');
        $from = $earliest === null ? Carbon::today('UTC') : Carbon::parse($earliest, 'UTC')->startOfDay();

        for ($day = $from->copy(); $day->lte(Carbon::today('UTC')->addDays(3)); $day->addDay()) {
            $this->partitionFor($day);
        }

        // Everything so far is history.
        DB::statement('
            insert into driver_location_history (driver_id, lat, lng, h3_cell, accuracy_m, recorded_at, created_at)
            select driver_id, lat, lng, h3_cell, accuracy_m, recorded_at, coalesce(created_at, recorded_at)
              from driver_locations
        ');

        // And driver_locations keeps only each driver's current position.
        DB::statement('
            delete from driver_locations
             where id not in (select current_location_id from drivers where current_location_id is not null)
        ');
    }

    public function down(): void
    {
        DB::statement('drop table if exists driver_location_history cascade');
    }

    private function partitionFor(Carbon $day): void
    {
        $name = 'driver_location_history_'.$day->format('Ymd');
        $start = $day->toDateString();
        $end = $day->copy()->addDay()->toDateString();

        DB::statement("create table if not exists \"{$name}\" partition of driver_location_history
                       for values from ('{$start} 00:00:00+00') to ('{$end} 00:00:00+00')");
    }
};
