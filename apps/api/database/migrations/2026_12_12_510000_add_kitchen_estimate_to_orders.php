<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the kitchen said the food would be ready, and the arrival that makes
 * for the customer (close-out: prep time from the POS or kitchen). Before a
 * driver is found there is no delivery estimate, so the customer's arrival
 * window and the iPhone's Live Activity read these.
 *
 * Two nullable columns: added on a live database without rewriting the
 * table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestampTz('estimated_ready_at')->nullable();
            $table->timestampTz('estimated_arrival_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['estimated_ready_at', 'estimated_arrival_at']));
    }
};
