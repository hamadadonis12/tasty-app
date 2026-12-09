<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Cash that a restaurant or a driver already holds is set against what they
 * are paid (review F1, F4).
 *
 * - orders.cash_collected_by says who took the cash: the driver at the door,
 *   or the restaurant at the counter for a pickup. Before, a cash pickup had
 *   no record at all, was paid out to the restaurant as if TastyLife held
 *   the money, and showed as "not paid" in every reconciliation.
 * - settlement_statements / settlement_lines get cash_held_minor: money the
 *   party already has, taken off the net. A restaurant statement can now be
 *   negative: the restaurant owes TastyLife its commission.
 * - driver_cash_entries is the drivers' cash ledger: cash collected at the
 *   door (+), handed in to an administrator (-), and set against a statement
 *   (-). The balance is what the driver holds for TastyLife.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('cash_collected_by', 16)->nullable();
        });
        DB::statement("update orders set cash_collected_by = 'driver' where cash_collected_at is not null");
        DB::statement("alter table orders add constraint orders_cash_collected_by_known check (cash_collected_by in ('driver', 'restaurant'))");

        Schema::table('settlement_statements', function (Blueprint $table): void {
            $table->bigInteger('cash_held_minor')->default(0);
        });
        DB::statement('alter table settlement_statements drop constraint settlement_statements_net');
        DB::statement('alter table settlement_statements add constraint settlement_statements_net check (net_minor = gross_minor - commission_minor + adjustments_minor - cash_held_minor)');

        // A negative statement is carried forward to the party's next one
        // (PR #50 review 4).
        DB::statement('alter table settlement_statements drop constraint settlement_statements_status_known');
        DB::statement("alter table settlement_statements add constraint settlement_statements_status_known check (status in ('issued', 'paid', 'carried_forward'))");

        Schema::table('settlement_lines', function (Blueprint $table): void {
            $table->bigInteger('cash_held_minor')->default(0);
        });
        DB::statement('alter table settlement_lines drop constraint settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'adjustment', 'cash'))");

        Schema::create('driver_cash_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained()->restrictOnDelete();
            // collected | handed_in | deducted
            $table->string('kind', 16);
            // Signed: positive adds to what the driver holds.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('settlement_statement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->nullable();

            $table->index(['driver_id', 'currency']);
            $table->index('order_id');
            $table->index('settlement_statement_id');
            $table->index('actor_id');
        });
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_kind_known check (kind in ('collected', 'handed_in', 'deducted'))");
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_sign check ((kind = 'collected' and amount_minor > 0) or (kind <> 'collected' and amount_minor < 0))");
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_currency_known check (currency in ('CDF', 'USD'))");
        // One collection per order, one deduction per statement and currency: a retried
        // handover or statement run never counts cash twice.
        DB::statement("create unique index driver_cash_collected_once on driver_cash_entries (order_id) where kind = 'collected'");
        // Per currency: one statement may take cash held in francs and in
        // dollars (PR #50 review 3).
        DB::statement("create unique index driver_cash_deducted_once on driver_cash_entries (settlement_statement_id, currency) where kind = 'deducted'");
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('driver_cash_entries');
        Schema::dropIfExists('driver_cash_entries');

        DB::statement('alter table settlement_lines drop constraint settlement_lines_kind_known');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'adjustment'))");
        Schema::table('settlement_lines', function (Blueprint $table): void {
            $table->dropColumn('cash_held_minor');
        });

        DB::statement('alter table settlement_statements drop constraint settlement_statements_status_known');
        DB::statement("alter table settlement_statements add constraint settlement_statements_status_known check (status in ('issued', 'paid'))");
        DB::statement('alter table settlement_statements drop constraint settlement_statements_net');
        DB::statement('alter table settlement_statements add constraint settlement_statements_net check (net_minor = gross_minor - commission_minor + adjustments_minor)');
        Schema::table('settlement_statements', function (Blueprint $table): void {
            $table->dropColumn('cash_held_minor');
        });

        DB::statement('alter table orders drop constraint orders_cash_collected_by_known');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('cash_collected_by');
        });
    }
};
