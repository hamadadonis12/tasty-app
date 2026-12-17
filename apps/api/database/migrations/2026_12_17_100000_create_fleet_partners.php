<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Fleet partners: courier companies whose own drivers deliver TastyLife
 * orders (enterprise gaps, "Fleet partners ... Missing"; docs/fleet/README.md).
 *
 * - fleet_partners: the company, its city, contacts and whether it may work;
 * - fleet_members: the people who run it in the fleet portal (owner or
 *   dispatcher), one fleet per login;
 * - drivers.fleet_partner_id: the fleet a driver works for. managed_by says
 *   'fleet' exactly when it is set (a check, added NOT VALID then validated);
 *   the fleet may pause one of its drivers without touching their KYC;
 * - driver_shifts and fleet_shift_targets: booked hours, and how many drivers
 *   the fleet wants on the road each hour of the week;
 * - fleet_cash_entries: cash a fleet took from its drivers for TastyLife, and
 *   what it handed on. driver_cash_entries gets the matching 'handed_to_fleet'
 *   kind, so a driver's balance goes down when the fleet takes the cash.
 *
 * New tables and nullable columns only: safe on a live database. The
 * constraints on existing tables are added NOT VALID and validated after.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fleet_partners', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name', 120);
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->string('contact_email', 190)->nullable();
            // active | suspended
            $table->string('status', 16)->default('active');
            $table->string('suspended_reason', 500)->nullable();
            $table->timestampTz('suspended_at')->nullable();
            // When on, its drivers get orders only during a booked shift.
            $table->boolean('require_shift')->default(false);
            // Who made it: an id the Identity module checks, no key across the module line.
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampsTz();

            $table->index('city_id');
            $table->index('created_by');
        });
        DB::statement("alter table fleet_partners add constraint fleet_partners_status_known check (status in ('active', 'suspended'))");
        DB::statement('create unique index fleet_partners_name_per_city on fleet_partners (city_id, lower(name))');

        Schema::create('fleet_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            // One fleet per login: the portal never has to ask which one.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // owner | dispatcher
            $table->string('role', 16);
            $table->timestampsTz();

            $table->index('fleet_partner_id');
        });
        DB::statement("alter table fleet_members add constraint fleet_members_role_known check (role in ('owner', 'dispatcher'))");

        Schema::table('drivers', function (Blueprint $table): void {
            $table->foreignId('fleet_partner_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('fleet_paused_at')->nullable();
            $table->string('fleet_paused_reason', 500)->nullable();
            $table->index('fleet_partner_id');
        });
        DB::statement("alter table drivers add constraint drivers_fleet_matches_managed_by check ((managed_by = 'fleet') = (fleet_partner_id is not null)) not valid");
        DB::statement('alter table drivers validate constraint drivers_fleet_matches_managed_by');

        Schema::create('driver_shifts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // booked | cancelled
            $table->string('status', 16)->default('booked');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestampsTz();

            $table->index(['fleet_partner_id', 'starts_at']);
            $table->index(['driver_id', 'starts_at']);
            $table->index('created_by');
            $table->index('cancelled_by');
        });
        DB::statement("alter table driver_shifts add constraint driver_shifts_status_known check (status in ('booked', 'cancelled'))");
        DB::statement('alter table driver_shifts add constraint driver_shifts_ends_after_start check (ends_at > starts_at)');

        Schema::create('fleet_shift_targets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            // ISO day of the week, 1 (Monday) to 7 (Sunday), in the fleet's city time.
            $table->unsignedSmallInteger('weekday');
            $table->unsignedSmallInteger('hour');
            $table->unsignedSmallInteger('drivers_needed');
            $table->timestampsTz();

            $table->unique(['fleet_partner_id', 'weekday', 'hour']);
        });
        DB::statement('alter table fleet_shift_targets add constraint fleet_shift_targets_slot check (weekday between 1 and 7 and hour between 0 and 23 and drivers_needed <= 500)');

        Schema::create('fleet_cash_entries', function (Blueprint $table): void {
            $table->id();
            // Fleets belong to Drivers, this ledger to Payments: ids without keys across the line.
            $table->unsignedBigInteger('fleet_partner_id');
            // received (+): taken from one of its drivers; handed_in (-): given to TastyLife.
            $table->string('kind', 16);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->foreignId('driver_cash_entry_id')->nullable()->unique()->constrained('driver_cash_entries')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->nullable();

            $table->index(['fleet_partner_id', 'currency']);
            $table->index('driver_id');
            $table->index('actor_id');
        });
        DB::statement("alter table fleet_cash_entries add constraint fleet_cash_entries_kind_known check (kind in ('received', 'handed_in'))");
        DB::statement("alter table fleet_cash_entries add constraint fleet_cash_entries_sign check ((kind = 'received' and amount_minor > 0 and driver_id is not null) or (kind = 'handed_in' and amount_minor < 0))");
        DB::statement("alter table fleet_cash_entries add constraint fleet_cash_entries_currency_known check (currency in ('CDF', 'USD'))");

        Schema::table('driver_cash_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('fleet_partner_id')->nullable();
            $table->index('fleet_partner_id');
        });
        DB::statement('alter table driver_cash_entries drop constraint driver_cash_entries_kind_known');
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_kind_known check (kind in ('collected', 'handed_in', 'deducted', 'handed_to_fleet')) not valid");
        DB::statement('alter table driver_cash_entries validate constraint driver_cash_entries_kind_known');
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_fleet_kind check ((kind = 'handed_to_fleet') = (fleet_partner_id is not null)) not valid");
        DB::statement('alter table driver_cash_entries validate constraint driver_cash_entries_fleet_kind');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('fleet_cash_entries');
        RefuseToDropData::unlessEmpty('driver_shifts');
        RefuseToDropData::unlessEmpty('fleet_partners');

        DB::statement('alter table driver_cash_entries drop constraint if exists driver_cash_entries_fleet_kind');
        DB::statement('alter table driver_cash_entries drop constraint if exists driver_cash_entries_kind_known');
        DB::statement("alter table driver_cash_entries add constraint driver_cash_entries_kind_known check (kind in ('collected', 'handed_in', 'deducted'))");
        Schema::table('driver_cash_entries', function (Blueprint $table): void {
            $table->dropIndex(['fleet_partner_id']);
            $table->dropColumn('fleet_partner_id');
        });

        Schema::dropIfExists('fleet_cash_entries');
        Schema::dropIfExists('fleet_shift_targets');
        Schema::dropIfExists('driver_shifts');

        DB::statement('alter table drivers drop constraint if exists drivers_fleet_matches_managed_by');
        Schema::table('drivers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('fleet_partner_id');
            $table->dropColumn(['fleet_paused_at', 'fleet_paused_reason']);
        });

        Schema::dropIfExists('fleet_members');
        Schema::dropIfExists('fleet_partners');
    }
};
