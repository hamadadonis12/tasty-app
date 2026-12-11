<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When the driver carrying a delivery first came within about 500 m of the
 * drop-off (HungerStation plan D1). The customer is told "Your driver is
 * close" once per delivery: the location fix that sets this sends the
 * push, and no later one does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->timestampTz('driver_nearby_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropColumn('driver_nearby_at');
        });
    }
};
