<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * TastyLife Plus and the points rules (docs/ops/tastylife-plus.md).
 *
 * - plus_plans: what a membership costs, how long it lasts and what it gives.
 * - plus_subscriptions: one customer's membership, paid, a trial or a gift,
 *   with its current period. At most one live membership per customer.
 * - plus_benefit_uses: each free delivery a membership gave, so a monthly
 *   limit can be counted and a cancelled order gives its use back.
 * - reward_vouchers: a free-delivery voucher bought with points.
 * - orders: what Plus and a voucher took off (part of discount_centimes,
 *   paid by TastyLife, never by the restaurant).
 * - loyalty_entries may now be 'expired': points that ran out.
 * - payments: a payment can be for a membership (purpose 'plus'), so it has
 *   no order.
 *
 * Customer, order and administrator ids are plain numbers without a foreign
 * key: these tables are the Customers module's, and a key into another
 * module's table is one more thing a later split has to undo
 * (CrossModuleForeignKeysTest).
 *
 * Safe on a live database: new tables; new nullable or constant-default
 * columns (no table rewrite); constraints added NOT VALID, then validated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plus_plans', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('code', 40)->unique();
            $table->string('name_en', 80);
            $table->string('name_fr', 80);
            $table->string('description_en', 500)->nullable();
            $table->string('description_fr', 500)->nullable();
            $table->bigInteger('price_minor');
            $table->char('currency', 3)->default('CDF');
            $table->unsignedSmallInteger('period_days');
            // Free delivery rules, points multiplier and other perks.
            $table->jsonb('benefits');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestampsTz();
        });
        DB::statement('alter table plus_plans add constraint plus_plans_price_check check (price_minor >= 0)');
        DB::statement('alter table plus_plans add constraint plus_plans_period_check check (period_days between 1 and 366)');

        Schema::create('plus_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('plus_plan_id')->constrained()->restrictOnDelete();
            // pending_payment, active, expired, failed
            $table->string('status', 20);
            // paid, trial, gift
            $table->string('source', 10);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 30)->nullable();
            $table->timestampTz('renewal_requested_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->bigInteger('price_minor')->default(0);
            $table->char('currency', 3)->default('CDF');
            $table->string('payment_method', 32)->nullable();
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestampsTz();

            $table->index('customer_id');
            $table->index('plus_plan_id');
            $table->index(['status', 'ends_at']);
        });
        DB::statement("alter table plus_subscriptions add constraint plus_subscriptions_status_known check (status in ('pending_payment', 'active', 'expired', 'failed'))");
        DB::statement("alter table plus_subscriptions add constraint plus_subscriptions_source_known check (source in ('paid', 'trial', 'gift'))");
        // One live membership per customer: a second join returns the first.
        DB::statement("create unique index plus_subscriptions_one_live on plus_subscriptions (customer_id) where status in ('pending_payment', 'active')");

        Schema::create('plus_benefit_uses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plus_subscription_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('order_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('used_at');
            $table->timestampTz('released_at')->nullable();

            $table->unique('order_id');
            $table->index(['customer_id', 'used_at']);
            $table->index('plus_subscription_id');
        });

        Schema::create('reward_vouchers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->unsignedInteger('points_spent');
            // available, used, expired
            $table->string('status', 12);
            $table->timestampTz('expires_at');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3)->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();

            $table->index(['customer_id', 'status']);
            $table->index('order_id');
        });
        DB::statement("alter table reward_vouchers add constraint reward_vouchers_kind_known check (kind in ('free_delivery'))");
        DB::statement("alter table reward_vouchers add constraint reward_vouchers_status_known check (status in ('available', 'used', 'expired'))");

        Schema::table('orders', function (Blueprint $table): void {
            $table->bigInteger('plus_discount_centimes')->default(0);
            $table->bigInteger('voucher_discount_centimes')->default(0);
        });

        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral', 'goodwill', 'compensation', 'expired')) not valid");
        DB::statement('alter table loyalty_entries validate constraint loyalty_entries_reason_known');

        DB::statement('alter table payments alter column order_id drop not null');
        DB::statement('alter table payments add column if not exists plus_subscription_id bigint');
        DB::statement('create index if not exists payments_plus_subscription_id_index on payments (plus_subscription_id)');
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        DB::statement("alter table payments add constraint payments_purpose_known check (purpose in ('order', 'tip', 'plus')) not valid");
        DB::statement('alter table payments validate constraint payments_purpose_known');
        // An order payment has an order; a membership payment has a membership.
        DB::statement("alter table payments add constraint payments_has_subject check ((purpose = 'plus' and plus_subscription_id is not null) or (purpose <> 'plus' and order_id is not null)) not valid");
        DB::statement('alter table payments validate constraint payments_has_subject');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('plus_benefit_uses', 'plus_subscriptions', 'plus_plans', 'reward_vouchers');

        if (DB::table('payments')->where('purpose', 'plus')->exists()) {
            throw new RuntimeException('Rolling back would leave membership payments the old rules refuse. This migration refuses.');
        }

        if (DB::table('loyalty_entries')->where('reason', 'expired')->exists()) {
            throw new RuntimeException('Rolling back would leave expired points the old rule refuses. This migration refuses.');
        }

        DB::statement('alter table payments drop constraint if exists payments_has_subject');
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        DB::statement("alter table payments add constraint payments_purpose_known check (purpose in ('order', 'tip')) not valid");
        DB::statement('drop index if exists payments_plus_subscription_id_index');
        DB::statement('alter table payments drop column if exists plus_subscription_id');
        DB::statement('alter table payments alter column order_id set not null');

        DB::statement('alter table loyalty_entries drop constraint if exists loyalty_entries_reason_known');
        DB::statement("alter table loyalty_entries add constraint loyalty_entries_reason_known check (reason in ('earned', 'redeemed', 'reversed', 'adjustment', 'bonus', 'referral', 'goodwill', 'compensation')) not valid");

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['plus_discount_centimes', 'voucher_discount_centimes']);
        });

        Schema::dropIfExists('reward_vouchers');
        Schema::dropIfExists('plus_benefit_uses');
        Schema::dropIfExists('plus_subscriptions');
        Schema::dropIfExists('plus_plans');
    }
};
