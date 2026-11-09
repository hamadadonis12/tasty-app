<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Invitation tokens, apart from password-reset tokens.
 *
 * An invitation has to survive a weekend - the owner reads the email on
 * Monday - while a reset link should die within the hour. The password broker
 * holds one row per email per table, so sharing a table would mean one expiry
 * for both, and a reset requested by an attacker who knows the address would
 * silently replace an invitation still waiting to be opened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_invitation_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_invitation_tokens');
    }
};
