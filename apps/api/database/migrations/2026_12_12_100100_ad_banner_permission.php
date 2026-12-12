<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Promoted banners ("ads") on the customer app get their own permission:
 * putting a picture in front of every customer is a different thing from
 * editing a restaurant. The administrator role holds it, like every
 * administrative permission (RolesAndPermissionsSeeder).
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.ads.manage', 'web');
        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo('admin.ads.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing it would strip it from every account that
        // holds it.
    }
};
