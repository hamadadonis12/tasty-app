<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Commission, settlement statements, disputes and a daily reconciliation
 * (audit G-110, G-123).
 *
 * There is no payment provider behind any of this: money moves outside the
 * system, and these tables record what is owed, what was marked paid and by
 * whom. Every amount is an integer of minor units with its currency beside it,
 * and nothing adds two currencies together.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * What TastyLife keeps from a restaurant's orders: a percentage of the
         * food subtotal (in basis points: 1500 = 15%) and/or a fixed amount per
         * order, from one date until the next rule starts.
         */
        Schema::create('commission_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('percent_bps')->default(0);
            $table->bigInteger('fixed_minor')->default(0);
            $table->char('currency', 3);
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_to')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['restaurant_id', 'effective_from']);
            $table->index('created_by');
        });
        DB::statement('alter table commission_rules add constraint commission_rules_values check (percent_bps <= 10000 and fixed_minor >= 0)');
        DB::statement("alter table commission_rules add constraint commission_rules_currency_known check (currency in ('CDF', 'USD'))");
        DB::statement('alter table commission_rules add constraint commission_rules_period check (effective_to is null or effective_to > effective_from)');

        /*
         * One statement per restaurant (or driver), per currency, per period.
         */
        Schema::create('settlement_statements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('number', 40)->unique();
            $table->string('party_type', 16);
            $table->foreignId('restaurant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->char('currency', 3);
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->unsignedInteger('line_count')->default(0);
            $table->bigInteger('gross_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->bigInteger('adjustments_minor')->default(0);
            $table->bigInteger('net_minor')->default(0);
            // issued | paid
            $table->string('status', 16)->default('issued');
            $table->timestampTz('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_reference', 120)->nullable();
            $table->string('payment_note', 255)->nullable();
            $table->timestampsTz();

            $table->index('restaurant_id');
            $table->index('driver_id');
            $table->index('city_id');
            $table->index('paid_by');
            $table->index(['status', 'period_start']);
        });
        // NULLS NOT DISTINCT: a restaurant statement has no driver, and two
        // such rows must still count as the same party.
        DB::statement('create unique index one_statement_per_party_period on settlement_statements (party_type, restaurant_id, driver_id, currency, period_start) nulls not distinct');
        DB::statement("alter table settlement_statements add constraint settlement_statements_party check ((party_type = 'restaurant' and restaurant_id is not null and driver_id is null) or (party_type = 'driver' and driver_id is not null and restaurant_id is null))");
        DB::statement("alter table settlement_statements add constraint settlement_statements_status_known check (status in ('issued', 'paid'))");
        DB::statement("alter table settlement_statements add constraint settlement_statements_currency_known check (currency in ('CDF', 'USD'))");
        DB::statement('alter table settlement_statements add constraint settlement_statements_net check (net_minor = gross_minor - commission_minor + adjustments_minor)');

        /*
         * What a statement is made of. An order (or a delivery) can appear on
         * one statement only - the unique indexes below are the guarantee that
         * a re-run of the job never pays anything twice.
         */
        Schema::create('settlement_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_statement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('settlement_adjustment_id')->nullable();
            $table->string('kind', 24);
            $table->string('reference', 40);
            $table->timestampTz('occurred_at');
            $table->bigInteger('gross_minor')->default(0);
            $table->bigInteger('commission_minor')->default(0);
            $table->bigInteger('adjustment_minor')->default(0);
            $table->bigInteger('net_minor')->default(0);
            $table->timestampTz('created_at')->nullable();

            $table->index('settlement_statement_id');
            $table->index('delivery_id');
            $table->index('settlement_adjustment_id');
        });
        DB::statement("create unique index settlement_lines_order_once on settlement_lines (order_id) where kind = 'order'");
        DB::statement("create unique index settlement_lines_delivery_once on settlement_lines (delivery_id) where kind = 'delivery'");
        DB::statement('create index settlement_lines_order_id_idx on settlement_lines (order_id)');
        DB::statement("alter table settlement_lines add constraint settlement_lines_kind_known check (kind in ('order', 'delivery', 'adjustment'))");

        /*
         * A correction an administrator records (or a resolved dispute
         * creates): positive is owed to the party, negative is taken back. It
         * is carried onto the next statement for that party and currency.
         */
        Schema::create('settlement_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('party_type', 16);
            $table->foreignId('restaurant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            // A code (App\Domain\Settlements\AdjustmentReason) plus the
            // administrator's own note, stored as written.
            $table->string('reason_code', 40);
            $table->string('note', 500)->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('dispute_id')->nullable();
            $table->foreignId('settlement_statement_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('restaurant_id');
            $table->index('driver_id');
            $table->index('order_id');
            $table->index('dispute_id');
            $table->index('settlement_statement_id');
            $table->index('created_by');
        });
        DB::statement("alter table settlement_adjustments add constraint settlement_adjustments_party check ((party_type = 'restaurant' and restaurant_id is not null and driver_id is null) or (party_type = 'driver' and driver_id is not null and restaurant_id is null))");
        DB::statement("alter table settlement_adjustments add constraint settlement_adjustments_currency_known check (currency in ('CDF', 'USD'))");
        DB::statement('alter table settlement_adjustments add constraint settlement_adjustments_not_zero check (amount_minor <> 0)');
        DB::statement('alter table settlement_lines add constraint settlement_lines_adjustment_foreign foreign key (settlement_adjustment_id) references settlement_adjustments (id) on delete restrict');

        // --- Disputes --------------------------------------------------------

        Schema::create('disputes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            // customer | restaurant
            $table->string('opened_by_party', 16);
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason_code', 40);
            // The opener's own words, stored as written.
            $table->text('description')->nullable();
            // open | investigating | resolved | rejected
            $table->string('status', 16)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_code', 40)->nullable();
            $table->bigInteger('resolution_amount_minor')->nullable();
            $table->char('currency', 3);
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->index('order_id');
            $table->index('opened_by');
            $table->index('assigned_to');
            $table->index('resolved_by');
            $table->index(['status', 'created_at']);
        });
        DB::statement("alter table disputes add constraint disputes_status_known check (status in ('open', 'investigating', 'resolved', 'rejected'))");
        DB::statement("alter table disputes add constraint disputes_party_known check (opened_by_party in ('customer', 'restaurant'))");
        DB::statement("alter table disputes add constraint disputes_currency_known check (currency in ('CDF', 'USD'))");
        // One open dispute per order and party at a time.
        DB::statement("create unique index disputes_one_open_per_party on disputes (order_id, opened_by_party) where status in ('open', 'investigating')");

        // The audit trail of a dispute: every change, who made it and when.
        Schema::create('dispute_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispute_id')->constrained()->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->string('actor_party', 16);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestampTz('occurred_at');

            $table->index(['dispute_id', 'occurred_at']);
            $table->index('actor_id');
        });

        DB::statement('alter table settlement_adjustments add constraint settlement_adjustments_dispute_foreign foreign key (dispute_id) references disputes (id) on delete restrict');

        // --- Reconciliation --------------------------------------------------

        Schema::create('reconciliation_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->date('business_date');
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            // Per currency: orders delivered, payments recorded, cash
            // collected, settled amounts.
            $table->jsonb('totals');
            $table->unsignedInteger('orders_checked')->default(0);
            $table->unsignedInteger('mismatch_count')->default(0);
            $table->timestampTz('generated_at');
            $table->timestampsTz();

            $table->unique(['city_id', 'business_date']);
        });

        Schema::create('reconciliation_mismatches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reconciliation_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('code', 48);
            $table->char('currency', 3);
            $table->bigInteger('expected_minor')->nullable();
            $table->bigInteger('actual_minor')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index('reconciliation_report_id');
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty(
            'settlement_statements', 'settlement_lines', 'settlement_adjustments', 'commission_rules',
            'disputes', 'dispute_events', 'reconciliation_reports',
        );

        Schema::dropIfExists('reconciliation_mismatches');
        Schema::dropIfExists('reconciliation_reports');
        DB::statement('alter table settlement_adjustments drop constraint if exists settlement_adjustments_dispute_foreign');
        Schema::dropIfExists('dispute_events');
        Schema::dropIfExists('disputes');
        Schema::dropIfExists('settlement_lines');
        Schema::dropIfExists('settlement_adjustments');
        Schema::dropIfExists('settlement_statements');
        Schema::dropIfExists('commission_rules');
    }
};
