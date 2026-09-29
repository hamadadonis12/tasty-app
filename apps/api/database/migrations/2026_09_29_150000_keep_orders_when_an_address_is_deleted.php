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
        Schema::table('orders', function ($table): void {
            $table->dropForeign(['customer_address_id']);
        });

        DB::statement('delete from orders where customer_address_id is null');
        DB::statement('alter table orders alter column customer_address_id set not null');

        Schema::table('orders', function ($table): void {
            $table->foreign('customer_address_id')
                ->references('id')->on('customer_addresses')
                ->cascadeOnDelete();
        });
    }
};
