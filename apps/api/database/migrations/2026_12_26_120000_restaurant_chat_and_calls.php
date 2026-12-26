<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The restaurant joins an order's chat and calls (owner request, Dec 2026):
 * - restaurant and driver: either may write or call the other;
 * - restaurant and customer: only the restaurant starts. The customer can
 *   answer a conversation the restaurant opened, never open one.
 *
 * order_chat_messages: like delivery_chat_messages (text encrypted, numbers
 * and emails hidden, deleted after 30 days), one row per message, in one of
 * two threads of an order. The order, branch and user ids are kept without
 * a foreign key, as for call_sessions (Ordering and Identity own those).
 *
 * call_sessions: a third side, the restaurant. A call to the restaurant
 * rings the branch, and whoever answers becomes the callee, so
 * callee_user_id is null while it rings. A restaurant's call to the customer
 * of a pickup order has no delivery, so delivery_id may be null too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('branch_id');
            // The driver thread belongs to one delivery: a driver the order
            // was taken from never sees the next driver's messages.
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->cascadeOnDelete();
            // 'driver' (restaurant and driver) or 'customer' (restaurant and customer)
            $table->string('thread', 10);
            // 'restaurant', 'driver' or 'customer'
            $table->string('sender_role', 10);
            $table->unsignedBigInteger('sender_user_id');
            $table->text('body')->nullable();
            $table->string('quick_reply', 32)->nullable();
            $table->boolean('masked')->default(false);
            $table->uuid('client_id')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['order_id', 'thread', 'id']);
            $table->index(['branch_id', 'read_at']);
            $table->index('created_at');
            $table->unique(['order_id', 'thread', 'sender_role', 'client_id']);
        });

        DB::statement("alter table order_chat_messages add constraint order_chat_messages_thread check (thread in ('driver', 'customer'))");
        DB::statement("alter table order_chat_messages add constraint order_chat_messages_sender_role check (sender_role in ('restaurant', 'driver', 'customer'))");
        DB::statement("alter table order_chat_messages add constraint order_chat_messages_side check ((thread = 'driver' and sender_role in ('restaurant', 'driver')) or (thread = 'customer' and sender_role in ('restaurant', 'customer')))");
        DB::statement('alter table order_chat_messages add constraint order_chat_messages_has_content check (body is not null or quick_reply is not null)');

        // Nullable columns with no default: no table rewrite.
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->string('callee_role', 10)->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->index(['branch_id', 'status']);
        });
        DB::statement('alter table call_sessions alter column delivery_id drop not null');
        DB::statement('alter table call_sessions alter column driver_id drop not null');
        DB::statement('alter table call_sessions alter column callee_user_id drop not null');

        DB::statement('alter table call_sessions drop constraint call_sessions_caller_role');
        DB::statement("alter table call_sessions add constraint call_sessions_caller_role check (caller_role in ('customer', 'driver', 'restaurant'))");
        DB::statement("alter table call_sessions add constraint call_sessions_callee_role check (callee_role is null or callee_role in ('customer', 'driver', 'restaurant'))");
        DB::statement('alter table call_sessions drop constraint call_sessions_ended_by');
        DB::statement("alter table call_sessions add constraint call_sessions_ended_by check (ended_by is null or ended_by in ('customer', 'driver', 'restaurant', 'system'))");
        // A call with the restaurant always says which branch.
        DB::statement("alter table call_sessions add constraint call_sessions_branch check ((caller_role <> 'restaurant' and coalesce(callee_role, '') <> 'restaurant') or branch_id is not null)");
        // The customer never calls the restaurant.
        DB::statement("alter table call_sessions add constraint call_sessions_no_customer_to_restaurant check (not (caller_role = 'customer' and callee_role = 'restaurant'))");

        DB::statement('alter table call_signals drop constraint call_signals_sender_role');
        DB::statement("alter table call_signals add constraint call_signals_sender_role check (sender_role in ('customer', 'driver', 'restaurant'))");
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('order_chat_messages');
        Schema::dropIfExists('order_chat_messages');

        DB::statement('alter table call_signals drop constraint call_signals_sender_role');
        DB::statement("alter table call_signals add constraint call_signals_sender_role check (sender_role in ('customer', 'driver'))");
        DB::statement('alter table call_sessions drop constraint call_sessions_no_customer_to_restaurant');
        DB::statement('alter table call_sessions drop constraint call_sessions_branch');
        DB::statement('alter table call_sessions drop constraint call_sessions_ended_by');
        DB::statement("alter table call_sessions add constraint call_sessions_ended_by check (ended_by is null or ended_by in ('customer', 'driver', 'system'))");
        DB::statement('alter table call_sessions drop constraint call_sessions_callee_role');
        DB::statement('alter table call_sessions drop constraint call_sessions_caller_role');
        DB::statement("alter table call_sessions add constraint call_sessions_caller_role check (caller_role in ('customer', 'driver'))");
        Schema::table('call_sessions', function (Blueprint $table): void {
            $table->dropIndex(['branch_id', 'status']);
            $table->dropColumn(['callee_role', 'branch_id']);
        });
    }
};
