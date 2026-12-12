<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Chat between an order's customer and its driver (package "After ordering",
 * item 4; docs/ops/order-chat.md), beside the in-app calls.
 *
 * One row per message, tied to the delivery (a driver the order was taken
 * from never sees the next driver's messages). The text is encrypted with
 * the application key before it is stored, and phone numbers and email
 * addresses typed into it are hidden before that (DeliveryChat::mask), so
 * neither side can pass on a number. A quick reply ("I'm outside") is kept
 * as its code and worded in the reader's language when shown.
 *
 * Messages are deleted 30 days after they were sent (chat:prune, daily).
 *
 * A new, empty table: created with its constraints directly. The order and
 * user ids are kept without a foreign key, as for call_sessions (Ordering
 * and Identity own those tables; docs/architecture/service-boundaries.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            // 'customer' or 'driver'
            $table->string('sender_role', 10);
            $table->unsignedBigInteger('sender_user_id');
            // Encrypted text; null for a quick reply.
            $table->text('body')->nullable();
            $table->string('quick_reply', 32)->nullable();
            // Something that looked like a phone number or an email was hidden.
            $table->boolean('masked')->default(false);
            // The sender's own id for the message, so a resent message is kept once.
            $table->uuid('client_id')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['delivery_id', 'id']);
            $table->index('order_id');
            $table->index('created_at');
            $table->unique(['delivery_id', 'sender_role', 'client_id']);
        });

        DB::statement("alter table delivery_chat_messages add constraint delivery_chat_messages_sender_role check (sender_role in ('customer', 'driver'))");
        DB::statement('alter table delivery_chat_messages add constraint delivery_chat_messages_has_content check (body is not null or quick_reply is not null)');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('delivery_chat_messages');
        Schema::dropIfExists('delivery_chat_messages');
    }
};
