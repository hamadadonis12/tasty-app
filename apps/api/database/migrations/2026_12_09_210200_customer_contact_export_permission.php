<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Customers' phone numbers and emails in downloaded lists need their own
 * permission (PR #60 review, tracker NF-169).
 *
 * The administrator role holds it, like every administrative permission
 * (roles are not split into narrower ones; RolesAndPermissionsSeeder): an
 * administrator may still need to call the customers of a list of orders.
 * But a download leaves the contact columns out unless it asks for them,
 * and the audit entry says when it did; an account given single
 * permissions (orders and downloads, say) does not get phone numbers with
 * them.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.customer.contact.export', 'web');
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo('admin.customer.contact.export');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing it would strip it from every account that
        // holds it.
    }
};
