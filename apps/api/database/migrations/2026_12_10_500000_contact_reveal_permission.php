<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * "Show number" on the console's order, customer, failed-delivery and driver
 * pages needs its own permission. The pages show phone numbers masked; the
 * full number comes from a separate request that checks this and writes an
 * audit entry.
 *
 * The administrator role holds it, like every administrative permission
 * (roles are not split; RolesAndPermissionsSeeder). An account given single
 * permissions (orders, say) sees only the masked number.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.contact.reveal', 'web');
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo('admin.contact.reveal');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing it would strip it from every account that
        // holds it.
    }
};
