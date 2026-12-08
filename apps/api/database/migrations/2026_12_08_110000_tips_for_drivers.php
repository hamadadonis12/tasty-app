<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Tips for drivers (tracker #54).
 *
 * orders.tip_centimes is the tip the customer gave, in the order's currency,
 * kept apart from total_centimes so nothing that counts restaurant revenue,
 * commission or statements ever includes it. tip_source says how it came:
 * "checkout" (paid with the order: in cash to the driver, or in the same
 * mobile-money payment) or "after_delivery" (a payment of its own, within a
 * day of delivery).
 *
 * driver_earnings gains a kind: one "delivery" row per delivery as before, and
 * at most one "tip" row. The unique index moves from delivery_id to
 * (delivery_id, kind), so each is still written exactly once.
 *
 * payments gains a purpose: "order" for the order itself, "tip" for a tip
 * paid after delivery. One live payment per order and purpose.
 *
 * settlement_lines may carry a "tip" line: a tip the customer paid TastyLife
 * by mobile money is paid on to the driver with their statement. A tip given
 * in cash is already in the driver's hand and is never paid twice.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table orders add column if not exists tip_centimes bigint not null default 0');
        DB::statement('alter table orders add column if not exists tip_source varchar(16) null');
        DB::statement('alter table orders add column if not exists tip_added_at timestamp(0) with time zone null');
        DB::statement('alter table orders drop constraint if exists orders_tip_known');
        DB::statement("alter table orders add constraint orders_tip_known check (tip_centimes >= 0 and (tip_source is null or tip_source in ('checkout', 'after_delivery')) and (tip_centimes = 0 or tip_source is not null)) not valid");
        DB::statement('alter table orders validate constraint orders_tip_known');

        DB::statement("alter table driver_earnings add column if not exists kind varchar(16) not null default 'delivery'");
        DB::statement('alter table driver_earnings drop constraint if exists driver_earnings_kind_known');
        DB::statement("alter table driver_earnings add constraint driver_earnings_kind_known check (kind in ('delivery', 'tip')) not valid");
        DB::statement('alter table driver_earnings validate constraint driver_earnings_kind_known');
        DB::statement('create unique index concurrently if not exists driver_earnings_delivery_kind_unique on driver_earnings (delivery_id, kind)');
        DB::statement('alter table driver_earnings drop constraint if exists driver_earnings_delivery_id_unique');

        DB::statement("alter table payments add column if not exists purpose varchar(16) not null default 'order'");
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        DB::statement("alter table payments add constraint payments_purpose_known check (purpose in ('order', 'tip')) not valid");
        DB::statement('alter table payments validate constraint payments_purpose_known');
        DB::statement("create unique index concurrently if not exists payments_one_live_per_order_purpose on payments (order_id, purpose) where status in ('pending', 'processing', 'succeeded')");
        DB::statement('drop index concurrently if exists payments_one_live_per_order');

        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'tip', 'adjustment')) not valid");
        DB::statement('alter table settlement_lines validate constraint settlement_lines_kind_known');
        DB::statement("create unique index concurrently if not exists settlement_lines_tip_once on settlement_lines (delivery_id) where kind = 'tip'");
    }

    public function down(): void
    {
        // Tips are money owed to drivers: never dropped by a rollback.
        if (DB::table('orders')->where('tip_centimes', '>', 0)->exists()
            || DB::table('driver_earnings')->where('kind', 'tip')->exists()
            || DB::table('payments')->where('purpose', 'tip')->exists()) {
            throw new RuntimeException('Rolling back would delete the record of tips owed to drivers. This migration refuses.');
        }

        DB::statement('drop index concurrently if exists settlement_lines_tip_once');
        DB::statement('alter table settlement_lines drop constraint if exists settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'adjustment'))");

        DB::statement("create unique index concurrently if not exists payments_one_live_per_order on payments (order_id) where status in ('pending', 'processing', 'succeeded')");
        DB::statement('drop index concurrently if exists payments_one_live_per_order_purpose');
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        DB::statement('alter table payments drop column if exists purpose');

        DB::statement('alter table driver_earnings add constraint driver_earnings_delivery_id_unique unique (delivery_id)');
        DB::statement('drop index concurrently if exists driver_earnings_delivery_kind_unique');
        DB::statement('alter table driver_earnings drop constraint if exists driver_earnings_kind_known');
        DB::statement('alter table driver_earnings drop column if exists kind');

        DB::statement('alter table orders drop constraint if exists orders_tip_known');
        DB::statement('alter table orders drop column if exists tip_added_at');
        DB::statement('alter table orders drop column if exists tip_source');
        DB::statement('alter table orders drop column if exists tip_centimes');
    }
};
