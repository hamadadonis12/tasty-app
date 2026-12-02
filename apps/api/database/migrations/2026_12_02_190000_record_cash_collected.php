<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cash on delivery, recorded (audit G-109): how much the driver collected
 * and when, so cash owed by drivers can be settled. Nothing recorded it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->integer('cash_collected_centimes')->nullable();
            $table->timestampTz('cash_collected_at')->nullable();
            $table->foreignId('cash_collected_by_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->index('cash_collected_by_driver_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cash_collected_by_driver_id');
            $table->dropColumn(['cash_collected_centimes', 'cash_collected_at']);
        });
    }
};
