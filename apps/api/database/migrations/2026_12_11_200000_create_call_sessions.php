<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * In-app calls between a customer and their driver (owner request, like Keeta;
 * docs/ops/in-app-calls.md).
 *
 * - call_sessions: one row per call: the delivery it was about, who called
 *   whom, when it rang, was answered and ended, and how long it lasted. No
 *   sound is ever stored, nor any phone number.
 * - call_signals: the short technical messages two phones swap to connect
 *   (WebRTC "offer", "answer" and network candidates). They hold the phones'
 *   network addresses, so they are deleted as soon as the call is over;
 *   `calls:expire` removes any left behind.
 * - device_tokens.voip_token: an iPhone's separate push token for incoming
 *   calls (Apple PushKit), so a call rings with the app closed.
 *
 * New, empty tables: created with their constraints directly. The user and
 * driver ids are kept without a foreign key (Identity owns users, Drivers
 * owns drivers; docs/architecture/service-boundaries.md), and so is the
 * order id, kept so the console can list an order's calls in one query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_sessions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('driver_id');
            // 'customer' or 'driver': who pressed "Call".
            $table->string('caller_role', 10);
            $table->unsignedBigInteger('caller_user_id');
            $table->unsignedBigInteger('callee_user_id');
            $table->string('status', 12)->default('ringing');
            $table->timestampTz('ringing_until');
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            // 'customer', 'driver' or 'system' (no answer, time limit).
            $table->string('ended_by', 10)->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestampsTz();
            $table->index('delivery_id');
            $table->index('order_id');
            $table->index(['status', 'ringing_until']);
            $table->index(['caller_user_id', 'status']);
            $table->index(['callee_user_id', 'status']);
        });

        DB::statement("alter table call_sessions add constraint call_sessions_caller_role check (caller_role in ('customer', 'driver'))");
        DB::statement("alter table call_sessions add constraint call_sessions_status check (status in ('ringing', 'active', 'ended', 'declined', 'missed', 'cancelled', 'failed'))");
        DB::statement("alter table call_sessions add constraint call_sessions_ended_by check (ended_by is null or ended_by in ('customer', 'driver', 'system'))");
        // One call at a time per delivery: two people pressing "Call" at the
        // same moment get one call, not two.
        DB::statement("create unique index call_sessions_one_live_per_delivery on call_sessions (delivery_id) where status in ('ringing', 'active')");

        Schema::create('call_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('call_session_id')->constrained('call_sessions')->cascadeOnDelete();
            $table->string('sender_role', 10);
            $table->string('kind', 10);
            $table->text('payload');
            $table->timestampTz('created_at');
            $table->index(['call_session_id', 'id']);
            $table->index('created_at');
        });

        DB::statement("alter table call_signals add constraint call_signals_kind check (kind in ('offer', 'answer', 'candidate'))");
        DB::statement("alter table call_signals add constraint call_signals_sender_role check (sender_role in ('customer', 'driver'))");

        // A nullable column with no default: no table rewrite, safe on a live table.
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('voip_token', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropColumn('voip_token');
        });
        Schema::dropIfExists('call_signals');
        Schema::dropIfExists('call_sessions');
    }
};
