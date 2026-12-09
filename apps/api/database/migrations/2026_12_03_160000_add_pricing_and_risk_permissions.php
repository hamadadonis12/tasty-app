<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Two new administrator permissions: setting delivery fees and tax rates
 * (audit G-115), and reviewing risk flags (audit G-118).
 *
 * Created here rather than left to the seeder, so a deploy that only
 * migrates cannot leave the new console pages answering 500. Administrators
 * get both; a narrower administrator account gets them only when granted.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['admin.pricing.manage', 'admin.risk.manage'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::where('name', 'tastylife_admin')->where('guard_name', 'web')->first()
            ?->givePermissionTo(['admin.pricing.manage', 'admin.risk.manage']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Permissions are left in place: removing one would strip it from
        // every account that holds it.
    }
};
