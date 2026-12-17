<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Fleet partners (docs/fleet/README.md): the fleet_manager account type with
 * its one permission, and the console permission to manage fleets. Super
 * admin and City manager hold the console one (AdminRole). A few rows: safe
 * on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('fleet.operate', 'web');
        Permission::findOrCreate('admin.fleet.manage', 'web');
        Role::findOrCreate('fleet_manager', 'web')->givePermissionTo('fleet.operate');

        foreach (['admin:super_admin', 'admin:city_manager'] as $role) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo('admin.fleet.manage');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::where('name', 'fleet_manager')->where('guard_name', 'web')->delete();
        Permission::whereIn('name', ['fleet.operate', 'admin.fleet.manage'])->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
