<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Who may use the admin console, by network address (docs/ops/admin-vpn.md).
 *
 * - admin_network_allowances: addresses and ranges added in the console, or
 *   approved after a "Request access", each with who added it, why, and an
 *   optional end date. Never deleted: removing one sets revoked_at, so the
 *   list keeps its history beside the audit trail.
 * - admin_access_requests: "Request access" from an address that is not
 *   allowed. Only a hash of the emailed link's token is kept.
 *
 * New, empty tables: nothing here locks a table in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_access_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ip_address', 45);
            $table->string('user_agent', 255)->nullable();
            // SHA-256 of the emailed link's token; cleared once used.
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestampTz('token_expires_at')->nullable();
            // unconfirmed (link sent) | waiting (for a decision) | approved | denied | expired
            $table->string('status', 12)->default('unconfirmed');
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'ip_address']);
            $table->index('decided_by');
        });

        DB::statement("alter table admin_access_requests add constraint admin_access_requests_status check (status in ('unconfirmed', 'waiting', 'approved', 'denied', 'expired'))");

        Schema::create('admin_network_allowances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // One address (203.0.113.7/32) or a range, written as its network.
            $table->string('cidr', 49);
            $table->string('label', 160);
            // manual (added in the console) | vpn (the VPN's range) | request (an approved request)
            $table->string('source', 8)->default('manual');
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('access_request_id')->nullable()->constrained('admin_access_requests')->nullOnDelete();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestampsTz();

            $table->index('access_request_id');
            $table->index('added_by');
            $table->index('revoked_by');
        });

        DB::statement("alter table admin_network_allowances add constraint admin_network_allowances_source check (source in ('manual', 'vpn', 'request'))");
        // What the address check reads: the entries still in force.
        DB::statement('create index admin_network_allowances_active on admin_network_allowances (expires_at) where revoked_at is null');

        // Who may change the list: administrators, and accounts granted it.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.network.manage', 'web');
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo('admin.network.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('admin_network_allowances', 'admin_access_requests');

        Schema::dropIfExists('admin_network_allowances');
        Schema::dropIfExists('admin_access_requests');
        // The permission is left in place, like the others: removing it would
        // strip it from every account that holds it.
    }
};
