<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            /*
             * The client's key for this order.
             *
             * Held on the order itself rather than only in idempotency_keys,
             * so "has this customer already placed this order" is one indexed
             * lookup and cannot drift from the orders table it is protecting.
             */
            $table->string('idempotency_key')->nullable()->after('reference');

            $table->integer('loyalty_points_redeemed')->default(0)->after('total_centimes');
            $table->integer('discount_centimes')->default(0)->after('loyalty_points_redeemed');
        });

        /*
         * One order per key per customer.
         *
         * The guarantee against a double tap, and it has to be a database
         * constraint: a check followed by an insert is two steps, and both
         * requests pass the check before either writes.
         */
        DB::statement(<<<'SQL'
            create unique index one_order_per_idempotency_key
            on orders (customer_id, idempotency_key)
            where idempotency_key is not null
        SQL);
    }

    public function down(): void
    {
        DB::statement('drop index if exists one_order_per_idempotency_key');

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['idempotency_key', 'loyalty_points_redeemed', 'discount_centimes']);
        });
    }
};
