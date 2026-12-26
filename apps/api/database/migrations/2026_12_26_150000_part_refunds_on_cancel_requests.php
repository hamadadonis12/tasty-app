<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Part of an order given back to the customer's TastyLife wallet, from the
 * order page's cancel and refund drawer (portal redesign: "How much: whole
 * order, or part of it"). The order is not cancelled; the row records the
 * amount, who pays it and, above the limit, the second admin's decision.
 * Mobile money takes back whole payments only, so a part goes to the wallet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_cancel_requests', function (Blueprint $table): void {
            $table->string('kind', 8)->default('cancel');
        });
        DB::statement("ALTER TABLE order_cancel_requests ADD CONSTRAINT order_cancel_requests_kind CHECK (kind IN ('cancel', 'part'))");
        // One waiting request per order still holds for both kinds.
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_cancel_requests DROP CONSTRAINT IF EXISTS order_cancel_requests_kind');
        Schema::table('order_cancel_requests', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
