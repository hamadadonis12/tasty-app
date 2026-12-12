<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role as PermissionRole;
use Tests\TestCase;

/**
 * What the migrations alone leave (tracker B1), without the seeder: what a
 * live database gets on deploy. Another change that gives a new permission
 * to the account type instead of to Super admin fails here.
 */
final class AdminRolesMigrationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_migrations_alone_move_every_permission_from_the_account_type_to_super_admin(): void
    {
        $accountType = PermissionRole::findByName(Role::TastyLifeAdmin->value, 'web');
        $this->assertSame([], $accountType->permissions()->pluck('name')->all(), 'The account type must not grant anything; give new permissions to the admin:super_admin role.');

        $super = PermissionRole::findByName(AdminRole::SuperAdmin->roleName(), 'web');
        $this->assertEqualsCanonicalizing(
            array_map(fn (Permission $p): string => $p->value, Permission::administrative()),
            $super->permissions()->pluck('name')->all(),
        );
    }
}
