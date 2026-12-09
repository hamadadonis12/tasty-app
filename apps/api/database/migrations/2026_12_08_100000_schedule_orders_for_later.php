<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Orders for later (tracker G-124).
 *
 * A customer can choose a time slot instead of "as soon as possible". Such an
 * order is placed with status `scheduled`: it is priced, paid (if paid
 * online) and its stock is taken at once, but the restaurant only receives it
 * when the scheduler releases it, at the slot minus the kitchen's preparation
 * time and the travel estimate. Then it becomes an ordinary `placed` order.
 *
 * scheduled_for is the start of the slot the customer chose; released_at is
 * when it reached the restaurant; scheduled_travel_minutes is the travel
 * estimate taken at placement, so the release time does not change because a
 * route estimate changed later.
 *
 * Additive and safe on a live table: nullable columns, the status rule is
 * added NOT VALID and validated without blocking writes, the index is built
 * concurrently.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table orders add column if not exists scheduled_for timestamp(0) with time zone null');
        DB::statement('alter table orders add column if not exists released_at timestamp(0) with time zone null');
        DB::statement('alter table orders add column if not exists scheduled_travel_minutes integer null');

        DB::statement('alter table orders drop constraint if exists orders_status_known');
        DB::statement("alter table orders add constraint orders_status_known check (\"status\" in ('scheduled', 'placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up', 'delivered', 'cancelled')) not valid");
        DB::statement('alter table orders validate constraint orders_status_known');

        DB::statement('alter table orders drop constraint if exists orders_schedule_shape');
        DB::statement("alter table orders add constraint orders_schedule_shape check (status <> 'scheduled' or scheduled_for is not null) not valid");
        DB::statement('alter table orders validate constraint orders_schedule_shape');

        // The scheduler's question every minute: which orders wait for release.
        DB::statement("create index concurrently if not exists orders_scheduled_index on orders (scheduled_for) where status = 'scheduled'");
    }

    public function down(): void
    {
        // A scheduled order cannot be represented without these columns.
        if (DB::table('orders')->where('status', 'scheduled')->exists()) {
            throw new RuntimeException('Rolling back would lose scheduled orders. Release or cancel them first.');
        }

        DB::statement('drop index concurrently if exists orders_scheduled_index');
        DB::statement('alter table orders drop constraint if exists orders_schedule_shape');
        DB::statement('alter table orders drop constraint if exists orders_status_known');
        DB::statement("alter table orders add constraint orders_status_known check (\"status\" in ('placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up', 'delivered', 'cancelled'))");
        DB::statement('alter table orders drop column if exists scheduled_travel_minutes');
        DB::statement('alter table orders drop column if exists released_at');
        DB::statement('alter table orders drop column if exists scheduled_for');
    }
};
