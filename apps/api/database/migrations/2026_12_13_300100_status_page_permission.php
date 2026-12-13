<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * The status page gets its own permission (staging report, finding 3). It
 * needed the platform-switches permission, which only Super admin holds, so
 * the people running operations could not tell customers about an outage.
 * Super admin and Operations dispatcher hold it (AdminRole); a team's own
 * roles can be given it on the Team page. A few rows: safe on a live
 * database.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('admin.status_page.manage', 'web');

        foreach (['admin:super_admin', 'admin:operations_dispatcher'] as $role) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo('admin.status_page.manage');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::where('name', 'admin.status_page.manage')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
