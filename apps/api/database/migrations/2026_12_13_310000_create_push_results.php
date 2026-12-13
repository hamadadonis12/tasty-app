<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What happened to each push on each phone, kept a few days for the admin
 * Push health page (owner request, 13 Dec 2026: "notifications do not
 * arrive" and nobody could see why).
 *
 * One row per phone per push, written by the results reader
 * (`push:results`) or, without Kafka, by the API's own sender. The token is
 * never stored: it is a credential for that phone. reason is a short code
 * the console turns into plain words (App\Application\Devices\PushReasons).
 * Pruned after push.results.keep_days by `model:prune`.
 *
 * Owned by Notifications. A new, empty table: nothing here locks anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_results', function (Blueprint $table): void {
            $table->id();
            $table->string('notification_id', 64)->index();
            // device_tokens.id, or live_activity_tokens.id for service "apns".
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('app', 16)->nullable();
            $table->string('service', 16);
            $table->string('platform', 16)->nullable();
            // delivered | unregistered | failed | expired
            $table->string('status', 16);
            $table->string('reason', 32)->nullable();
            $table->string('error', 300)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('created_at')->index();
        });
    }

    public function down(): void
    {
        // Monitoring history only: nothing else depends on it.
        Schema::dropIfExists('push_results');
    }
};
