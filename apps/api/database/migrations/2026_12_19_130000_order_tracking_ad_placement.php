<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A third place for a promoted banner: one card on the order tracking
 * screen while an order is on its way (design benchmark, Dec 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table ad_banners drop constraint if exists ad_banners_placement');
        DB::statement("alter table ad_banners add constraint ad_banners_placement check (placement in ('home_carousel', 'picked_for_you', 'order_tracking'))");
    }

    public function down(): void
    {
        DB::statement("delete from ad_banners where placement = 'order_tracking'");
        DB::statement('alter table ad_banners drop constraint if exists ad_banners_placement');
        DB::statement("alter table ad_banners add constraint ad_banners_placement check (placement in ('home_carousel', 'picked_for_you'))");
    }
};
