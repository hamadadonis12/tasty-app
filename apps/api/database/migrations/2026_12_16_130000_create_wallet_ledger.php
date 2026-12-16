<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The customer wallet (docs/ops/wallet.md).
 *
 * A double-entry ledger: every movement of money is one row in
 * wallet_transactions and two or more rows in wallet_entries whose amounts
 * add up to zero. A customer's balance is the sum of their account's
 * entries; wallet_accounts.balance_centimes is a copy of that sum, kept in
 * the same transaction under the account's row lock, so it is fast to read
 * and can always be checked against the entries. Entries and transactions
 * are never changed or deleted (a trigger refuses it); a mistake is put
 * right with a new transaction that reverses it.
 *
 * Also: transfers between customers (with their two-step confirmation),
 * saved cards (only the provider's token reference, brand, last four digits
 * and expiry - never the card number or the security code), top-ups as
 * payments of their own (payments.purpose = 'wallet_topup', no order), and
 * the part of an order paid from the wallet (orders.wallet_paid_centimes).
 *
 * Every step is safe on a live database: new tables, a nullable column
 * relaxed, a constant default (no table rewrite on PostgreSQL 11+), and
 * constraints added "not valid" then validated.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Customers, orders and logins belong to other modules: they are
         * pointed at by id, without a foreign key, so the ratchet on keys
         * across module lines (CrossModuleForeignKeysTest) does not grow.
         * The wallet code checks the ids it writes.
         */
        Schema::create('wallet_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // 'customer' (money TastyLife holds for a customer) or 'platform'
            // (the other side of each movement: top-ups received, orders
            // paid, adjustments).
            $table->string('kind', 16);
            $table->unsignedBigInteger('customer_id')->nullable();
            // For platform accounts: topups, orders, adjustments.
            $table->string('code', 32)->nullable();
            $table->char('currency', 3);
            $table->bigInteger('balance_centimes')->default(0);
            $table->timestampsTz();

            $table->unique(['customer_id', 'currency']);
            $table->unique(['code', 'currency']);
        });

        DB::statement("alter table wallet_accounts add constraint wallet_accounts_kind_known check (kind in ('customer', 'platform'))");
        DB::statement("alter table wallet_accounts add constraint wallet_accounts_owner check ((kind = 'customer' and customer_id is not null and code is null) or (kind = 'platform' and customer_id is null and code is not null))");
        // A customer can never owe the wallet: the last line of defence
        // behind the check made under the row lock.
        DB::statement("alter table wallet_accounts add constraint wallet_accounts_customer_not_negative check (kind <> 'customer' or balance_centimes >= 0)");

        Schema::create('wallet_transactions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // topup, order_payment, order_refund, transfer, transfer_reversal, adjustment
            $table->string('type', 24);
            // The same key twice is the same movement, never a second one.
            $table->string('idempotency_key', 191)->unique();
            $table->char('currency', 3);
            $table->bigInteger('amount_centimes');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('transfer_id')->nullable();
            // Who did it: the customer, or the administrator for an
            // adjustment or a reversal.
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->jsonb('details')->nullable();
            $table->timestampTz('created_at');

            $table->index(['type', 'created_at']);
            $table->index('order_id');
            $table->index('payment_id');
            $table->index('transfer_id');
        });

        DB::statement("alter table wallet_transactions add constraint wallet_transactions_type_known check (type in ('topup', 'order_payment', 'order_refund', 'transfer', 'transfer_reversal', 'adjustment'))");
        DB::statement('alter table wallet_transactions add constraint wallet_transactions_amount_positive check (amount_centimes > 0)');

        Schema::create('wallet_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('wallet_account_id')->constrained()->restrictOnDelete();
            // Positive adds to the account's balance, negative takes from it.
            $table->bigInteger('amount_centimes');
            $table->char('currency', 3);
            // The account's balance just after this entry.
            $table->bigInteger('balance_after_centimes');
            $table->timestampTz('created_at');

            $table->index(['wallet_account_id', 'id']);
            $table->index('wallet_transaction_id');
        });

        DB::statement('alter table wallet_entries add constraint wallet_entries_amount_not_zero check (amount_centimes <> 0)');

        Schema::create('wallet_transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('sender_customer_id');
            $table->unsignedBigInteger('recipient_customer_id');
            $table->bigInteger('amount_centimes');
            $table->char('currency', 3);
            $table->string('note', 140)->nullable();
            // awaiting_confirmation, completed, cancelled, expired, reversed
            $table->string('status', 24);
            $table->unsignedSmallInteger('confirm_attempts')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignId('wallet_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reversal_transaction_id')->nullable()->constrained('wallet_transactions')->restrictOnDelete();
            $table->unsignedBigInteger('reversed_by')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestampTz('reversed_at')->nullable();
            // Where it was asked from, for the fraud review (keyed hashes and
            // a short label, never the raw address).
            $table->string('ip_hash', 64)->nullable();
            $table->string('device_label', 32)->nullable();
            $table->timestampsTz();

            $table->index(['sender_customer_id', 'status', 'created_at']);
            $table->index(['recipient_customer_id', 'created_at']);
            $table->index(['status', 'created_at']);
            $table->index('wallet_transaction_id');
            $table->index('reversal_transaction_id');
        });

        DB::statement("alter table wallet_transfers add constraint wallet_transfers_status_known check (status in ('awaiting_confirmation', 'completed', 'cancelled', 'expired', 'reversed'))");
        DB::statement('alter table wallet_transfers add constraint wallet_transfers_amount_positive check (amount_centimes > 0)');
        DB::statement('alter table wallet_transfers add constraint wallet_transfers_not_to_self check (sender_customer_id <> recipient_customer_id)');
        DB::statement('alter table wallet_transactions add constraint wallet_transactions_transfer_fk foreign key (transfer_id) references wallet_transfers (id) on delete restrict');

        Schema::create('wallet_cards', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->unsignedBigInteger('customer_id');
            $table->string('provider', 32);
            // The provider's reference for the card, encrypted at rest. The
            // card number and security code never reach TastyLife.
            $table->text('provider_token');
            $table->string('provider_token_hash', 64);
            $table->string('brand', 24);
            $table->char('last4', 4);
            $table->unsignedTinyInteger('exp_month');
            $table->unsignedSmallInteger('exp_year');
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();

            $table->index(['customer_id', 'removed_at']);
            $table->unique(['provider', 'provider_token_hash']);
        });

        DB::statement('alter table wallet_cards add constraint wallet_cards_last4_digits check (last4 ~ \'^[0-9]{4}$\')');
        DB::statement('alter table wallet_cards add constraint wallet_cards_exp_month check (exp_month between 1 and 12)');

        /*
         * The ledger is written once. A row in wallet_entries or
         * wallet_transactions is never updated or deleted: a correction is a
         * new transaction. TRUNCATE (tests, a fresh environment) is not a
         * row change and is not stopped.
         */
        DB::unprepared(<<<'SQL'
            create or replace function wallet_ledger_is_written_once() returns trigger as $$
            begin
                raise exception 'The wallet ledger is written once: % on % is not allowed. Correct it with a new transaction.', tg_op, tg_table_name
                    using errcode = '55000';
            end;
            $$ language plpgsql;

            create trigger wallet_entries_written_once before update or delete on wallet_entries
                for each row execute function wallet_ledger_is_written_once();
            create trigger wallet_transactions_written_once before update or delete on wallet_transactions
                for each row execute function wallet_ledger_is_written_once();
            SQL);

        /*
         * Top-ups are payments without an order. order_id may already be
         * nullable (the Plus membership migration, 2026_12_16_120000, does
         * the same); dropping NOT NULL twice is harmless. The full list of
         * purposes is written out, Plus included, so whichever runs last
         * keeps every purpose allowed.
         */
        DB::statement('alter table payments alter column order_id drop not null');
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        DB::statement("alter table payments add constraint payments_purpose_known check (purpose in ('order', 'tip', 'plus', 'wallet_topup')) not valid");
        DB::statement('alter table payments validate constraint payments_purpose_known');
        // An order's payment and a tip always have their order; a wallet
        // top-up never has one.
        DB::statement("alter table payments add constraint payments_wallet_topup_has_no_order check (purpose <> 'wallet_topup' or order_id is null) not valid");
        DB::statement('alter table payments validate constraint payments_wallet_topup_has_no_order');
        DB::statement("alter table payments add constraint payments_order_purposes_have_order check (purpose not in ('order', 'tip') or order_id is not null) not valid");
        DB::statement('alter table payments validate constraint payments_order_purposes_have_order');

        /*
         * With Plus memberships merged in, payments_has_subject (Plus
         * migration) requires an order for every purpose but 'plus': a
         * wallet top-up is allowed too, without one.
         */
        if (Schema::hasColumn('payments', 'plus_subscription_id')) {
            DB::statement('alter table payments drop constraint if exists payments_has_subject');
            DB::statement("alter table payments add constraint payments_has_subject check ((purpose = 'plus' and plus_subscription_id is not null) or (purpose = 'wallet_topup' and order_id is null) or (purpose in ('order', 'tip') and order_id is not null)) not valid");
            DB::statement('alter table payments validate constraint payments_has_subject');
        }

        // The part of an order paid from the wallet at checkout.
        DB::statement('alter table orders add column if not exists wallet_paid_centimes bigint not null default 0');
        DB::statement('alter table orders add constraint orders_wallet_paid_not_negative check (wallet_paid_centimes >= 0) not valid');
        DB::statement('alter table orders validate constraint orders_wallet_paid_not_negative');
    }

    public function down(): void
    {
        // Never deletes records to undo a schema change (audit NF-049).
        RefuseToDropData::unlessEmpty('wallet_entries', 'wallet_transactions', 'wallet_transfers', 'wallet_cards', 'wallet_accounts');

        if (DB::table('payments')->where('purpose', 'wallet_topup')->exists()
            || DB::table('orders')->where('wallet_paid_centimes', '>', 0)->exists()) {
            throw new RuntimeException('Wallet top-ups or orders paid from the wallet exist; refusing to undo the wallet schema.');
        }

        DB::statement('alter table orders drop constraint if exists orders_wallet_paid_not_negative');
        DB::statement('alter table orders drop column if exists wallet_paid_centimes');
        DB::statement('alter table payments drop constraint if exists payments_order_purposes_have_order');
        if (Schema::hasColumn('payments', 'plus_subscription_id')) {
            DB::statement('alter table payments drop constraint if exists payments_has_subject');
            DB::statement("alter table payments add constraint payments_has_subject check ((purpose = 'plus' and plus_subscription_id is not null) or (purpose <> 'plus' and order_id is not null))");
        }
        DB::statement('alter table payments drop constraint if exists payments_wallet_topup_has_no_order');
        DB::statement('alter table payments drop constraint if exists payments_purpose_known');
        // order_id stays nullable: Plus payments have no order either.
        DB::statement("alter table payments add constraint payments_purpose_known check (purpose in ('order', 'tip', 'plus'))");

        DB::statement('alter table wallet_transactions drop constraint if exists wallet_transactions_transfer_fk');
        Schema::dropIfExists('wallet_cards');
        Schema::dropIfExists('wallet_entries');
        Schema::dropIfExists('wallet_transfers');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_accounts');
        DB::unprepared('drop function if exists wallet_ledger_is_written_once()');
    }
};
