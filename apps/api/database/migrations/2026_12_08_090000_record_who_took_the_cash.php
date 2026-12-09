<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Who took an order's cash: the driver at the door or the restaurant at the
 * counter for a pickup (review F1).
 *
 * Safe on a live orders table (PR #50 review): the column is nullable (no
 * rewrite), existing rows are filled in small batches outside one long
 * transaction, and the rule is added NOT VALID and validated without
 * blocking writes - the pattern of 2026_12_05_100000.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table orders add column if not exists cash_collected_by varchar(16) null');

        // Every cash collection recorded so far was a driver's (handover).
        do {
            $filled = DB::update("update orders set cash_collected_by = 'driver' where id in (
                select id from orders where cash_collected_at is not null and cash_collected_by is null limit 5000
            )");
        } while ($filled > 0);

        DB::statement('alter table orders drop constraint if exists orders_cash_collected_by_known');
        DB::statement("alter table orders add constraint orders_cash_collected_by_known check (cash_collected_by in ('driver', 'restaurant')) not valid");
        DB::statement('alter table orders validate constraint orders_cash_collected_by_known');
    }

    public function down(): void
    {
        DB::statement('alter table orders drop constraint if exists orders_cash_collected_by_known');
        DB::statement('alter table orders drop column if exists cash_collected_by');
    }
};
