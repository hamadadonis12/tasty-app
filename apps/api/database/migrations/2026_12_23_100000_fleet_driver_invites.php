<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A fleet adds a driver before the driver has the app (portal redesign,
 * Dec 2026): name, phone and vehicle are kept here, and when someone signs
 * up in the driver app with that phone number they join the fleet at once.
 *
 * A new table only: safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleet_driver_invites', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            // E.164, as users.phone.
            $table->string('phone', 32);
            $table->string('name', 120);
            $table->string('vehicle_type', 16);
            $table->string('plate', 20)->nullable();
            $table->unsignedBigInteger('invited_by')->nullable();
            // Set when the driver signed up and joined; null while waiting.
            $table->foreignId('driver_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->index('fleet_partner_id');
        });
        // One open invite per phone number, whichever fleet: a sign-up joins exactly one.
        DB::statement('create unique index fleet_driver_invites_one_open_per_phone on fleet_driver_invites (phone) where joined_at is null and cancelled_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_driver_invites');
    }
};
