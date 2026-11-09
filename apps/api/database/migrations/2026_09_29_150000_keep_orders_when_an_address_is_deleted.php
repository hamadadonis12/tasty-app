<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A deleted address must not take the order history with it.
 *
 * orders.customer_address_id cascaded on delete, so a customer tidying up
 * their saved addresses silently destroyed every order ever delivered to one -
 * their receipts, the branch's sales history and the earnings behind them.
 * Nobody would have seen it happen; the rows would simply stop existing.
 *
 * The address is now nulled instead. Everything a receipt needs already lives
 * in orders.address_snapshot, copied at capture, so the order still says where
 * it went - it just no longer points at a row the customer controls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function ($table): void {
            $table->dropForeign(['customer_address_id']);
        });

        DB::statement('alter table orders alter column customer_address_id drop not null');

        Schema::table('orders', function ($table): void {
            $table->foreign('customer_address_id')
                ->references('id')->on('customer_addresses')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        /*
         * Refuses rather than deleting.
         *
         * This used to `delete from orders where customer_address_id is null`
         * so it could restore the NOT NULL constraint - which meant rolling
         * back one migration destroyed every order whose address had since
         * been removed: receipts, earnings, loyalty history, all of it. No
         * schema change is worth that. If such orders exist the rollback
         * stops and says so; if none do, the old constraint comes back.
         */
        $orphaned = DB::table('orders')->whereNull('customer_address_id')->count();

        if ($orphaned > 0) {
            throw new RuntimeException(
                "{$orphaned} order(s) have no address because it was deleted. Rolling back would require "
                .'deleting those orders, so this migration refuses. Resolve them by hand if a rollback is truly needed.'
            );
        }

        Schema::table('orders', function ($table): void {
            $table->dropForeign(['customer_address_id']);
        });

        DB::statement('alter table orders alter column customer_address_id set not null');

        Schema::table('orders', function ($table): void {
            $table->foreign('customer_address_id')
                ->references('id')->on('customer_addresses')
                ->cascadeOnDelete();
        });
    }
};
