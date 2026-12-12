<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Trust and safety v2 (enterprise gaps B4). New, empty tables, plus three
 * nullable columns on personal_access_tokens (adding a nullable column with
 * no default does not rewrite the table, so it is safe on a live database).
 *
 * Owned by Risk (docs/architecture/service-boundaries.md):
 *  - risk_events: what the velocity rules count - orders, cancellations,
 *    failed payments, sign-ups, code requests - with the phone (install id),
 *    the network address and the phone number they came from. Addresses and
 *    numbers are kept only as keyed fingerprints (BlindIndex), never in the
 *    clear. Kept config('risk.keep_events_days') days (risk:prune).
 *  - promo_uses: which account got which promotion from which phone,
 *    number and mobile-money number, for the limits per phone.
 *  - risk_blocks: phones and numbers an administrator blocked.
 *  - risk_decisions: every automatic decision other than a plain pass
 *    (watched, asked for a code, held, blocked), for the audit.
 *  - device_integrity_checks: Play Integrity / App Attest / DeviceCheck
 *    verdicts per phone.
 *  - app_attest_keys: the App Attest keys iPhones registered.
 *
 * Owned by Identity:
 *  - known_sign_in_devices: the phones each account has signed in on, so a
 *    new one can be told to the account holder.
 *  - personal_access_tokens.install_id / platform / device_model: which phone a sign-in is,
 *    for the "signed-in devices" list.
 *
 * No foreign keys to other modules' tables (users, orders, customers), as
 * elsewhere: each module owns its own rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('risk_events', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->string('install_id', 64)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('phone_hash', 64)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestampTz('occurred_at');
        });

        DB::statement("alter table risk_events add constraint risk_events_kind check (kind in ('order_placed', 'order_cancelled', 'payment_failed', 'signup', 'otp_request', 'mock_location'))");
        DB::statement('create index risk_events_by_device on risk_events (kind, install_id, occurred_at) where install_id is not null');
        DB::statement('create index risk_events_by_ip on risk_events (kind, ip_hash, occurred_at) where ip_hash is not null');
        DB::statement('create index risk_events_by_phone on risk_events (kind, phone_hash, occurred_at) where phone_hash is not null');
        DB::statement('create index risk_events_by_user on risk_events (kind, user_id, occurred_at) where user_id is not null');
        DB::statement('create index risk_events_by_order on risk_events (order_id) where order_id is not null');
        DB::statement('create index risk_events_occurred_at on risk_events (occurred_at)');

        Schema::create('promo_uses', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            // Which promotion: the code's id, or "any" for kinds counted as one.
            $table->string('promo_key', 64);
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('install_id', 64)->nullable();
            $table->string('phone_hash', 64)->nullable();
            $table->string('payment_hash', 64)->nullable();
            $table->string('status', 10)->default('applied');
            $table->timestampsTz();
        });

        DB::statement("alter table promo_uses add constraint promo_uses_kind check (kind in ('discount_code', 'first_order', 'referral', 'voucher'))");
        DB::statement("alter table promo_uses add constraint promo_uses_status check (status in ('applied', 'released'))");
        DB::statement("create index promo_uses_by_device on promo_uses (kind, promo_key, install_id) where status = 'applied' and install_id is not null");
        DB::statement("create index promo_uses_by_phone on promo_uses (kind, promo_key, phone_hash) where status = 'applied' and phone_hash is not null");
        DB::statement("create index promo_uses_by_payment on promo_uses (kind, promo_key, payment_hash) where status = 'applied' and payment_hash is not null");
        DB::statement('create index promo_uses_by_order on promo_uses (order_id) where order_id is not null');
        DB::statement('create unique index promo_uses_one_per_order on promo_uses (kind, promo_key, order_id) where order_id is not null');

        Schema::create('risk_blocks', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('subject_type', 10);
            $table->string('subject_hash', 64);
            // What the console shows: "••••4567", or the start of an install id.
            $table->string('label', 40);
            $table->string('reason', 500);
            $table->unsignedBigInteger('risk_flag_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('lifted_at')->nullable();
            $table->unsignedBigInteger('lifted_by')->nullable();
            $table->timestampsTz();
        });

        DB::statement("alter table risk_blocks add constraint risk_blocks_subject_type check (subject_type in ('device', 'phone'))");
        DB::statement('create unique index risk_blocks_one_live on risk_blocks (subject_type, subject_hash) where lifted_at is null');

        Schema::create('risk_decisions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Where it was decided: checkout, signup, otp_request, sign_in.
            $table->string('checkpoint', 20);
            // The rule that decided, e.g. "velocity.orders.device", "block.phone".
            $table->string('rule', 60);
            $table->string('action', 10);
            // Set when a code was asked for and then given (step_up passed).
            $table->string('outcome', 20)->nullable();
            $table->jsonb('details')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestampTz('created_at');
        });

        DB::statement("alter table risk_decisions add constraint risk_decisions_action check (action in ('allow', 'step_up', 'hold', 'block'))");
        DB::statement('create index risk_decisions_recent on risk_decisions (created_at desc)');
        DB::statement('create index risk_decisions_by_action on risk_decisions (action, created_at desc)');

        Schema::create('device_integrity_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('install_id', 64);
            $table->string('app', 10);
            $table->string('platform', 10);
            $table->string('method', 20);
            $table->string('verdict', 10);
            $table->jsonb('reasons')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestampTz('checked_at');
        });

        DB::statement("alter table device_integrity_checks add constraint device_integrity_checks_method check (method in ('play_integrity', 'app_attest', 'device_check'))");
        DB::statement("alter table device_integrity_checks add constraint device_integrity_checks_verdict check (verdict in ('passed', 'failed'))");
        DB::statement('create index device_integrity_checks_latest on device_integrity_checks (install_id, app, checked_at desc)');
        DB::statement('create index device_integrity_checks_checked_at on device_integrity_checks (checked_at)');

        Schema::create('app_attest_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('key_id', 64)->unique();
            $table->string('install_id', 64);
            $table->string('app', 10);
            $table->text('public_key');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->string('environment', 12);
            $table->timestampsTz();
            $table->index(['install_id', 'app']);
        });

        Schema::create('known_sign_in_devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('app', 10);
            $table->string('install_id', 64);
            $table->timestampTz('first_seen_at');
            $table->timestampTz('last_seen_at');
            $table->unique(['user_id', 'app', 'install_id']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->string('install_id', 64)->nullable();
            $table->string('platform', 10)->nullable();
            // The phone's model as the app reports it ("Tecno Spark 10").
            $table->string('device_model', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn(['install_id', 'platform', 'device_model']);
        });

        Schema::dropIfExists('known_sign_in_devices');
        Schema::dropIfExists('app_attest_keys');
        Schema::dropIfExists('device_integrity_checks');
        Schema::dropIfExists('risk_decisions');
        Schema::dropIfExists('risk_blocks');
        Schema::dropIfExists('promo_uses');
        Schema::dropIfExists('risk_events');
    }
};
