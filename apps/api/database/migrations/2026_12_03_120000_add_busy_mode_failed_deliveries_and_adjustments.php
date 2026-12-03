<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Day-to-day operations (audit G-131).
 *
 * - Busy mode: a kitchen at its peak adds minutes to its preparation time
 *   for a while, instead of having only "close".
 * - Failed deliveries: a driver who cannot hand the food over (customer not
 *   answering, wrong address) reports it with a photo; operations decide what
 *   happens and the customer is told.
 * - Adjustments: an item that runs out after the order was accepted comes off
 *   the order, with a record of what the customer is owed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->unsignedSmallInteger('busy_extra_minutes')->default(0);
            $table->timestampTz('busy_until')->nullable();
        });

        Schema::create('delivery_failures', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 32);
            $table->string('note', 500)->nullable();
            // Encrypted photo on the documents disk, like driver documents.
            $table->string('evidence_path')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            // What the driver was told to do with the food.
            $table->string('food_instruction', 16);
            $table->timestampTz('reported_at');
            // open -> returned | discarded | redelivered
            $table->string('status', 16)->default('open');
            $table->string('resolution_note', 500)->nullable();
            $table->boolean('refund_due')->default(false);
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->unique('delivery_id');
            $table->index('order_id');
            $table->index('driver_id');
            $table->index('resolved_by');
            $table->index(['status', 'reported_at']);
        });

        DB::statement("alter table delivery_failures add constraint delivery_failures_reason_known check (reason in ('customer_unreachable', 'wrong_address', 'customer_refused', 'unsafe_location', 'other'))");
        DB::statement("alter table delivery_failures add constraint delivery_failures_status_known check (status in ('open', 'returned', 'discarded'))");

        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('delivery_failed_at')->nullable();
            $table->bigInteger('adjusted_centimes')->default(0);
        });

        // A line the restaurant can name when it takes something off, without
        // exposing the row's sequence number. Existing rows get one too.
        DB::statement('alter table order_items add column public_id uuid not null default gen_random_uuid()');
        DB::statement('create unique index order_items_public_id_unique on order_items (public_id)');

        Schema::create('order_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('item_name');
            $table->unsignedSmallInteger('quantity');
            $table->string('reason', 32);
            $table->string('note', 255)->nullable();
            // What came off the bill: the food, plus any tax on it.
            $table->bigInteger('amount_centimes');
            $table->bigInteger('tax_centimes')->default(0);
            // Record only - no provider is called. 'none' for an order paid
            // in cash on delivery: the driver simply collects less.
            $table->string('refund_status', 16);
            $table->bigInteger('refund_centimes')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('order_id');
            $table->index('order_item_id');
            $table->index('created_by');
        });

        DB::statement("alter table order_adjustments add constraint order_adjustments_refund_status_known check (refund_status in ('none', 'due'))");
        DB::statement('alter table order_adjustments add constraint order_adjustments_amounts_not_negative check (amount_centimes >= 0 and tax_centimes >= 0 and refund_centimes >= 0 and quantity > 0)');
        DB::statement('alter table orders add constraint orders_adjusted_not_negative check (adjusted_centimes >= 0)');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('delivery_failures', 'order_adjustments');

        DB::statement('alter table orders drop constraint if exists orders_adjusted_not_negative');
        Schema::dropIfExists('order_adjustments');
        DB::statement('drop index if exists order_items_public_id_unique');
        DB::statement('alter table order_items drop column if exists public_id');
        Schema::dropIfExists('delivery_failures');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['delivery_failed_at', 'adjusted_centimes']);
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn(['busy_extra_minutes', 'busy_until']);
        });
    }
};
