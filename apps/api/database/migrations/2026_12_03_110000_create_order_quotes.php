<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Locked price quotes (audit G-119).
 *
 * Checkout priced the cart, showed a total, and then priced it again from
 * scratch at Confirm: a fee rule or tax rate changed in between, and the
 * customer paid a number they never saw. A quote now holds the priced cart
 * for a few minutes under an id; placing the order with that id charges the
 * quoted amounts, or refuses and says why if the menu changed.
 *
 * Quotes are short-lived working data, not records, and are pruned daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_quotes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Null for a guest's quote; claimed by whoever places it.
            $table->foreignId('customer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('fulfilment', 16)->default('delivery');
            // Where it was priced for: the H3 cell, so "the same address"
            // does not depend on a coordinate's last decimal.
            $table->string('dropoff_cell', 16)->nullable();
            // A hash of what was asked for and of every menu row that priced
            // it, so a changed price or a changed basket is detectable.
            $table->string('cart_hash', 64);
            $table->string('menu_hash', 64);
            $table->jsonb('pricing');
            $table->bigInteger('total_centimes');
            $table->timestampTz('expires_at');
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('customer_id');
            $table->index('branch_id');
            $table->index('order_id');
            $table->index('expires_at');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('fulfilment', 16)->default('delivery');
            $table->uuid('quote_id')->nullable();
        });

        DB::statement("alter table orders add constraint orders_fulfilment_known check (fulfilment in ('delivery', 'pickup'))");
        DB::statement("alter table order_quotes add constraint order_quotes_fulfilment_known check (fulfilment in ('delivery', 'pickup'))");
    }

    public function down(): void
    {
        DB::statement('alter table orders drop constraint if exists orders_fulfilment_known');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['fulfilment', 'quote_id']);
        });
        Schema::dropIfExists('order_quotes');
    }
};
