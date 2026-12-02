<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The in-app notifications inbox and each customer's settings (audit G-112).
 * Notifications only ever reached a locked phone; nothing kept them, and
 * "mark all read" and the settings were not saved anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            // Translation keys, rendered in the reader's language when read.
            $table->string('title_key');
            $table->string('body_key');
            $table->jsonb('replace')->nullable();
            $table->jsonb('data')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['user_id', 'id']);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->boolean('notify_order_updates')->default(true);
            $table->boolean('notify_offers')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['notify_order_updates', 'notify_offers']);
        });
    }
};
