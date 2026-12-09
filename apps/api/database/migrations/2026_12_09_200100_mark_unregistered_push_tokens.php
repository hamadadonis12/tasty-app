<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A token the push service reports "unregistered" is marked first and only
 * forgotten once its sender's results for that window look healthy (PR #50
 * review 2). A misconfigured sender then cannot wipe tokens, not even a few
 * per window.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->timestampTz('unregistered_at')->nullable();
            $table->string('unregistered_service', 16)->nullable();
            // Which token was reported: a phone that registers a new one
            // before the window is judged keeps the new one.
            $table->char('unregistered_token_hash', 64)->nullable();
            $table->index('unregistered_at');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropIndex(['unregistered_at']);
            $table->dropColumn(['unregistered_at', 'unregistered_service', 'unregistered_token_hash']);
        });
    }
};
