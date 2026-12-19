<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The on-time promise (design benchmark, Dec 2026). promised_arrival_at is
 * the arrival time first given to the customer, kept as it was even when
 * the kitchen later runs late, so the promise cannot move. The late credit
 * is a 'goodwill' ledger line tied to the order: at most one per order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('promised_arrival_at')->nullable();
        });
        DB::statement("create unique index if not exists one_late_credit_per_order on loyalty_entries (order_id) where reason = 'goodwill' and order_id is not null and note = 'on_time:late'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists one_late_credit_per_order');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('promised_arrival_at');
        });
    }
};
