<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Where to send push notifications.
 *
 * One row per app install. The token is unique across users: when a phone
 * changes hands and the new owner signs in, the row moves to them rather than
 * the previous owner continuing to receive the new owner's order updates.
 * The language is the one the app was using when it registered, so a
 * notification arrives in the language the person reads.
 *
 * Replaces driver_devices, a driver-only placeholder nothing ever wrote to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 4096)->unique();
            $table->string('platform', 16);
            $table->string('app', 16);
            $table->string('locale', 8)->default('fr');
            $table->timestampTz('last_seen_at');
            $table->timestampsTz();

            $table->index('user_id');
        });

        DB::statement("alter table device_tokens add constraint device_tokens_platform_check check (platform in ('ios', 'android', 'web'))");
        DB::statement("alter table device_tokens add constraint device_tokens_app_check check (app in ('customer', 'driver'))");

        Schema::dropIfExists('driver_devices');
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('device_tokens');

        Schema::dropIfExists('device_tokens');

        Schema::create('driver_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->string('platform');
            $table->string('push_token')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['driver_id', 'device_name']);
        });
    }
};
