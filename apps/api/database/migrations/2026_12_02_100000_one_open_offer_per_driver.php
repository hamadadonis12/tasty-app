<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A driver holds at most one open offer (audit NF-033, G-152).
 *
 * Eligibility only looked at assigned deliveries, so the closest driver could
 * be the only person asked about several orders at once; and nothing stopped
 * two sweeps, or a sweep and the dispatch job, from sending the same driver
 * two offers. The check in DispatchService is the rule; this index is what
 * holds when two of them race.
 *
 * Any duplicates already open are closed first, keeping the newest.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            update dispatch_offers d
               set status = 'expired', responded_at = now(), updated_at = now()
             where d.status = 'offered'
               and exists (
                   select 1 from dispatch_offers newer
                    where newer.driver_id = d.driver_id
                      and newer.status = 'offered'
                      and newer.id > d.id
               )
        SQL);

        DB::statement("create unique index dispatch_offers_one_open_per_driver on dispatch_offers (driver_id) where status = 'offered'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists dispatch_offers_one_open_per_driver');
    }
};
