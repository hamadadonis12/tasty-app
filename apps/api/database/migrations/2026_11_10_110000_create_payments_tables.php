<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Mobile-money payments for orders.
 *
 * `payments` holds the current state; `payment_events` is the append-only
 * history of every move and every provider callback, so a disputed charge can
 * be traced to the message that caused it. The payer's number is kept only
 * as its last four digits: the full number is handed to the provider when the
 * payment starts and is not needed afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('method', 32);
            $table->string('payer_last4', 4);
            $table->bigInteger('amount_centimes');
            $table->char('currency', 3);
            $table->string('status', 16);
            $table->string('provider_reference')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestampTz('succeeded_at')->nullable();
            $table->timestampsTz();

            $table->index('order_id');
            $table->index('customer_id');
            $table->unique(['provider', 'provider_reference']);
        });

        DB::statement("alter table payments add constraint payments_status_check check (status in ('pending', 'processing', 'succeeded', 'failed', 'cancelled', 'refunded'))");
        DB::statement("alter table payments add constraint payments_method_check check (method in ('mpesa', 'orange_money', 'airtel_money'))");
        DB::statement('alter table payments add constraint payments_amount_check check (amount_centimes > 0)');

        // At most one payment in flight or settled per order: a second tap on
        // Pay must not start a second charge.
        DB::statement("create unique index payments_one_live_per_order on payments (order_id) where status in ('pending', 'processing', 'succeeded')");

        Schema::create('payment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->string('provider_event_id')->nullable();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->string('source', 16);
            $table->jsonb('details')->nullable();
            $table->timestampTz('created_at');

            $table->index('payment_id');
            // The same provider callback delivered twice is recorded once.
            $table->unique(['payment_id', 'provider_event_id']);
        });
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('payment_events', 'payments');

        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payments');
    }
};
