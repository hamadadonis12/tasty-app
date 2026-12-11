<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Driver agreements and payout accounts (tracker G-121).
 *
 * - driver_agreements: the terms drivers work under, one row per version. A
 *   version is a draft until an administrator publishes it; the newest
 *   published one is the one in force.
 * - driver_agreement_acceptances: who accepted which version, when, from
 *   which address and on which phone. A driver must have accepted the
 *   version in force before going online.
 * - driver_payout_accounts: where a driver's earnings are paid - a mobile
 *   money number and its network, or a bank account. The number itself is
 *   encrypted by the application; only a masked label ("M-Pesa ••• 4521") is
 *   stored in the clear. Each change is a new row, verified by an
 *   administrator and usable 24 hours after it was made at the earliest, so
 *   a stolen phone cannot redirect a week's pay overnight.
 * - settlement_statements.payout_destination: the masked label of the
 *   account a statement is paid to, written when it is issued and again
 *   when it is marked paid.
 *
 * New, empty tables: created with their constraints directly. The ids of
 * the administrators who publish or verify are kept without a foreign key
 * (Identity owns users; docs/architecture/service-boundaries.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_agreements', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('version', 40)->unique();
            $table->string('title', 160);
            $table->text('body');
            $table->string('language', 5)->default('fr');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedBigInteger('published_by_user_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestampsTz();
            $table->index('published_at');
        });

        Schema::create('driver_agreement_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->foreignId('driver_agreement_id')->constrained('driver_agreements')->restrictOnDelete();
            $table->timestampTz('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            // The app's install id (X-Device-Id), when it sends one.
            $table->string('device_id', 100)->nullable();
            $table->timestampsTz();
            $table->unique(['driver_id', 'driver_agreement_id']);
            $table->index('driver_agreement_id');
        });

        Schema::create('driver_payout_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->string('method', 20);
            // mobile money: mpesa, orange_money, airtel_money, afrimoney
            $table->string('network', 30)->nullable();
            // Encrypted by the application (number, holder, bank name...).
            $table->text('details');
            // Shown everywhere else: never the whole number.
            $table->string('label', 80);
            $table->string('status', 20)->default('pending');
            $table->timestampTz('submitted_at');
            $table->timestampTz('verified_at')->nullable();
            $table->unsignedBigInteger('verified_by_user_id')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by_user_id')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            // Not used for a payout before this moment (24 h after the change).
            $table->timestampTz('usable_from');
            $table->timestampsTz();
            $table->index(['driver_id', 'status']);
            $table->index('status');
        });

        DB::statement("alter table driver_payout_accounts add constraint driver_payout_accounts_method check (method in ('mobile_money', 'bank'))");
        DB::statement("alter table driver_payout_accounts add constraint driver_payout_accounts_status check (status in ('pending', 'verified', 'rejected', 'withdrawn'))");
        DB::statement("alter table driver_payout_accounts add constraint driver_payout_accounts_network check ((method = 'mobile_money') = (network is not null))");
        // One account waiting for review at a time: a new change replaces it.
        DB::statement("create unique index driver_payout_accounts_one_pending on driver_payout_accounts (driver_id) where status = 'pending'");

        Schema::table('settlement_statements', function (Blueprint $table): void {
            $table->string('payout_destination', 80)->nullable();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['admin.driver.agreement.manage', 'admin.driver.payout.verify'] as $permission) {
            Permission::findOrCreate($permission, 'web');
            Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('settlement_statements', function (Blueprint $table): void {
            $table->dropColumn('payout_destination');
        });
        Schema::dropIfExists('driver_payout_accounts');
        Schema::dropIfExists('driver_agreement_acceptances');
        Schema::dropIfExists('driver_agreements');
        // The permissions are left in place: removing them would strip them
        // from every account that holds them.
    }
};
