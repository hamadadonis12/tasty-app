<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Accounts\AdminRoles;
use App\Domain\Accounts\Permission as PermissionEnum;
use App\Domain\Accounts\Role as RoleEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent: safe to re-run, and it is the single source of truth for which
 * role holds which permission. Nothing else grants a default permission.
 */
final class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (PermissionEnum::cases() as $permission) {
            Permission::findOrCreate($permission->value, 'web');
        }

        foreach (RoleEnum::cases() as $role) {
            Role::findOrCreate($role->value, 'web')->syncPermissions(
                array_map(fn (PermissionEnum $p): string => $p->value, $role->defaultPermissions())
            );
        }

        // The ready-made administrator roles (tracker B1). A team's own
        // roles are data, made in the console, and left alone.
        app(AdminRoles::class)->syncSystemRoles();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
