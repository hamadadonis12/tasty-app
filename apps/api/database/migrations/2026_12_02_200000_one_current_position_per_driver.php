<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * One current-position row per driver, enforced by the database (audit
 * NF-060). Two first reports arriving together used to create two rows.
 *
 * Any existing duplicates are folded first: the row the driver points at is
 * kept (or the newest, if none), and the driver is pointed at it. History is
 * untouched; it lives in its own table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            with keep as (
                select distinct on (l.driver_id) l.driver_id, l.id
                  from driver_locations l
                  left join drivers d on d.id = l.driver_id and d.current_location_id = l.id
                 order by l.driver_id, (d.id is null), l.recorded_at desc, l.id desc
            )
            update drivers set current_location_id = keep.id
              from keep
             where drivers.id = keep.driver_id
               and drivers.current_location_id is distinct from keep.id
            SQL);

        DB::statement(<<<'SQL'
            delete from driver_locations l
             using drivers d
             where d.id = l.driver_id
               and d.current_location_id is distinct from l.id
            SQL);

        DB::statement('create unique index if not exists driver_locations_driver_id_unique on driver_locations (driver_id)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists driver_locations_driver_id_unique');
    }
};
