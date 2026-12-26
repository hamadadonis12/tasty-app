<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The delivery company and its drivers (portal redesign, Dec 2026):
 *
 * - driver_shift_requests: a driver asks to swap a shift or for a day off in
 *   the driver app; the company approves or declines in the logistics portal.
 * - driver_shifts.checked_in_at: when the driver first went online for the
 *   shift, so the company sees who checked in late.
 * - fleet_driver_notes: the company's own notes about one of its drivers.
 * - fleet_driver_invites.language / sms_sent_at: the language of the app
 *   link texted to a driver the company added, and when it was sent.
 *
 * - fleet_members.role may also be "accountant": money and statements only.
 *
 * New tables, nullable columns and a wider check: safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_shift_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            // swap: give one booked shift away; day_off: no shift on that date.
            $table->string('kind', 16);
            $table->foreignId('driver_shift_id')->nullable()->constrained()->nullOnDelete();
            $table->date('day')->nullable();
            $table->string('note', 300)->nullable();
            // pending, approved, declined, withdrawn.
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestampsTz();

            $table->index(['fleet_partner_id', 'status']);
            $table->index(['driver_id', 'status']);
        });

        Schema::table('driver_shifts', function (Blueprint $table): void {
            $table->timestampTz('checked_in_at')->nullable();
        });

        Schema::table('fleet_driver_invites', function (Blueprint $table): void {
            $table->string('language', 8)->nullable();
            $table->timestampTz('sms_sent_at')->nullable();
        });

        DB::statement('alter table fleet_members drop constraint if exists fleet_members_role_known');
        DB::statement("alter table fleet_members add constraint fleet_members_role_known check (role in ('owner', 'dispatcher', 'accountant'))");

        Schema::create('fleet_driver_notes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('fleet_partner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->unsignedBigInteger('written_by')->nullable();
            $table->timestampsTz();

            $table->index(['fleet_partner_id', 'driver_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_driver_notes');
        DB::statement("delete from fleet_members where role = 'accountant'");
        DB::statement('alter table fleet_members drop constraint if exists fleet_members_role_known');
        DB::statement("alter table fleet_members add constraint fleet_members_role_known check (role in ('owner', 'dispatcher'))");
        Schema::table('fleet_driver_invites', function (Blueprint $table): void {
            $table->dropColumn(['language', 'sms_sent_at']);
        });
        Schema::table('driver_shifts', function (Blueprint $table): void {
            $table->dropColumn('checked_in_at');
        });
        Schema::dropIfExists('driver_shift_requests');
    }
};
