<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Busy-time delivery fee (tracker G-124, #59).
 *
 * Administrators set, per city, when deliveries cost more: fixed periods
 * (days of the week and a time window, in the city's own time) and/or a
 * demand trigger (orders waiting for a driver compared with drivers online).
 * The surcharge is a fixed amount or a percentage of the delivery fee, with
 * a cap, and a share of it can go to the driver who carries the order.
 *
 * Orders keep what they were charged and the driver's share, so a rule
 * changed later never rewrites an old receipt or an earning. The delivery
 * keeps the bonus it pays the driver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('busy_fee_rules', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            // Null: every city.
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();

            // Fixed periods: weekdays (0 = Monday ... 6 = Sunday) and a window
            // in the city's local time. A window that ends before it starts
            // runs past midnight (22:00 - 02:00).
            $table->jsonb('days')->nullable();
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();

            // Demand: waiting orders per online driver, in basis points
            // (15000 = 1.5 waiting orders per driver), and at least this many
            // orders waiting, so one order and no driver at 3 a.m. is not "busy".
            $table->unsignedInteger('demand_ratio_basis_points')->nullable();
            $table->unsignedInteger('demand_min_waiting')->default(3);

            // fixed: surcharge_value is an amount in `currency`; percent: basis
            // points of the delivery fee (2500 = 25%).
            $table->string('surcharge_type', 10);
            $table->bigInteger('surcharge_value');
            $table->bigInteger('max_surcharge_centimes')->nullable();
            $table->char('currency', 3)->default('CDF');

            // The driver's part of the surcharge, in basis points (5000 = half).
            $table->unsignedInteger('driver_share_basis_points')->default(0);

            $table->boolean('active')->default(true);
            // The administrator who last changed it. No foreign key: a key to
            // users is one more line a split database has to cut (N-09).
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestampsTz();

            $table->index(['city_id', 'active']);
        });

        DB::statement("alter table busy_fee_rules add constraint busy_fee_rules_kind check (surcharge_type in ('fixed', 'percent'))");
        DB::statement('alter table busy_fee_rules add constraint busy_fee_rules_amounts check (
            surcharge_value >= 0 and coalesce(max_surcharge_centimes, 0) >= 0
            and driver_share_basis_points between 0 and 10000
            and (surcharge_type <> \'percent\' or surcharge_value <= 100000))');
        // A rule with no trigger would apply always, which is a price rise,
        // not busy-time pricing.
        DB::statement('alter table busy_fee_rules add constraint busy_fee_rules_has_trigger check (
            (days is not null and starts_at is not null and ends_at is not null)
            or demand_ratio_basis_points is not null)');

        Schema::table('orders', function (Blueprint $table): void {
            // What the customer paid as the busy-time fee, and how much of it
            // is owed to the driver, both in the order's currency.
            $table->bigInteger('busy_fee_centimes')->default(0);
            $table->bigInteger('busy_fee_driver_share_centimes')->default(0);
            // The rule that applied (its public id), for support questions.
            $table->uuid('busy_fee_rule_id')->nullable();
        });

        DB::statement('alter table orders add constraint orders_busy_fee_not_negative check (
            busy_fee_centimes >= 0 and busy_fee_driver_share_centimes >= 0
            and busy_fee_driver_share_centimes <= busy_fee_centimes)');

        Schema::table('deliveries', function (Blueprint $table): void {
            // The busy-time share included in payout_centimes, in the payout's currency.
            $table->bigInteger('busy_bonus_centimes')->default(0);
        });
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('busy_fee_rules');

        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropColumn('busy_bonus_centimes');
        });
        DB::statement('alter table orders drop constraint if exists orders_busy_fee_not_negative');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['busy_fee_centimes', 'busy_fee_driver_share_centimes', 'busy_fee_rule_id']);
        });
        Schema::dropIfExists('busy_fee_rules');
    }
};
