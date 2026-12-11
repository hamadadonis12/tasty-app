<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * iPhone Live Activities: the order card on the lock screen and the Dynamic
 * Island, kept up to date while the app is closed.
 *
 * Each Live Activity has its own push token, made by the phone for that one
 * order. The app sends it here; the API sends each change of the order to it
 * through the push service (APNs, push type "liveactivity"), and forgets it
 * once the order is delivered or cancelled.
 *
 * A new table, so nothing existing is locked or rewritten. No foreign keys to
 * orders or users: keys across module lines are what a later database split
 * has to cut (tracker N-09); the rows are short-lived and deleted when the
 * order ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_activity_tokens', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id');
            // The phone (the app's install id), so a phone that starts a new
            // Live Activity for the same order replaces its old token.
            $table->string('install_id', 64)->nullable();
            $table->string('token', 512);
            // The language the card is written in on that phone.
            $table->string('locale', 8)->default('fr');
            $table->timestampsTz();

            $table->unique(['order_id', 'token']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_activity_tokens');
    }
};
