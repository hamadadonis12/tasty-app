<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * How the customer chose to pay, and refunds through the gateway
 * (tracker CA-14, RM-21, RM-24).
 *
 * orders.payment_method is what was chosen at checkout: cash to the driver
 * (every order before this one) or a mobile-money network. A mobile-money
 * order waits for its payment: payment_due_at is the deadline, paid_at the
 * moment the provider confirmed it. The restaurant is shown the order only
 * once it is paid.
 *
 * On payments, a refund is asked of the provider once (refund_requested_at)
 * and its answer kept (refund_reference, refunded_at, refund_failure_reason).
 *
 * Additive and safe on a live table: the new columns are nullable or have a
 * constant default (no rewrite), the rule is added NOT VALID and validated
 * without blocking writes, and the indexes are built concurrently.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table orders add column if not exists payment_method varchar(16) not null default 'cash'");
        DB::statement('alter table orders add column if not exists payment_due_at timestamp(0) with time zone null');
        DB::statement('alter table orders add column if not exists paid_at timestamp(0) with time zone null');

        DB::statement('alter table orders drop constraint if exists orders_payment_method_known');
        DB::statement("alter table orders add constraint orders_payment_method_known check (payment_method in ('cash', 'mpesa', 'orange_money', 'airtel_money')) not valid");
        DB::statement('alter table orders validate constraint orders_payment_method_known');

        // The expiry job's question: which orders are still waiting to be paid.
        DB::statement('create index concurrently if not exists orders_awaiting_payment_index on orders (payment_due_at) where paid_at is null and payment_due_at is not null');

        DB::statement('alter table payments add column if not exists refund_requested_at timestamp(0) with time zone null');
        DB::statement('alter table payments add column if not exists refunded_at timestamp(0) with time zone null');
        DB::statement('alter table payments add column if not exists refund_reference varchar(255) null');
        DB::statement('alter table payments add column if not exists refund_failure_reason varchar(255) null');

        // One provider refund is one row: the same refund reported twice
        // cannot be recorded against two payments.
        DB::statement('create unique index concurrently if not exists payments_provider_refund_reference_unique on payments (provider, refund_reference) where refund_reference is not null');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists payments_provider_refund_reference_unique');
        DB::statement('alter table payments drop column if exists refund_failure_reason');
        DB::statement('alter table payments drop column if exists refund_reference');
        DB::statement('alter table payments drop column if exists refunded_at');
        DB::statement('alter table payments drop column if exists refund_requested_at');

        DB::statement('drop index concurrently if exists orders_awaiting_payment_index');
        DB::statement('alter table orders drop constraint if exists orders_payment_method_known');
        DB::statement('alter table orders drop column if exists paid_at');
        DB::statement('alter table orders drop column if exists payment_due_at');
        DB::statement('alter table orders drop column if exists payment_method');
    }
};
