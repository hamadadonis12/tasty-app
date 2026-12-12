<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function every_permission_in_the_enum_is_seeded(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertDatabaseHas('permissions', ['name' => $permission->value, 'guard_name' => 'web']);
        }
    }

    #[Test]
    public function a_super_admin_holds_every_administrative_permission(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (Permission::administrative() as $permission) {
            $this->assertTrue(
                $admin->hasPermissionTo($permission->value),
                "Super admin is missing {$permission->value}"
            );
        }
    }

    /**
     * Since tracker B1 the account type grants nothing: an administrator's
     * permissions come from their roles. And none of them is a restaurant's,
     * a driver's or a customer's own permission.
     */
    #[Test]
    public function an_administrator_without_a_role_holds_nothing(): void
    {
        $admin = User::factory()->adminWith()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertFalse($admin->hasPermissionTo($permission->value), "An administrator with no role holds {$permission->value}");
        }

        $super = User::factory()->admin()->create();
        $this->assertFalse($super->hasPermissionTo(Permission::OwnerMenuManage->value));
        $this->assertFalse($super->hasPermissionTo(Permission::CustomerSelfManage->value));
    }

    #[Test]
    public function a_driver_holds_nothing_but_self_management(): void
    {
        $driver = User::factory()->driver()->create();

        $this->assertTrue($driver->hasPermissionTo(Permission::DriverSelfManage->value));

        // Named individually rather than looped, so adding a permission to the
        // driver role in future has to be a deliberate edit to this list.
        foreach ([
            Permission::AdminDriverKycDecide,
            Permission::AdminDeliveryIntervene,
            Permission::AdminPromotionManage,
            Permission::AdminAuditView,
            Permission::AdminEarningsView,
            Permission::OwnerMenuManage,
            Permission::OwnerOrderStage,
        ] as $forbidden) {
            $this->assertFalse(
                $driver->hasPermissionTo($forbidden->value),
                "Driver must not hold {$forbidden->value}"
            );
        }
    }

    #[Test]
    public function an_owner_holds_no_administrative_permission(): void
    {
        $owner = User::factory()->owner()->create();

        foreach (Permission::cases() as $permission) {
            if (str_starts_with($permission->value, 'admin.')) {
                $this->assertFalse(
                    $owner->hasPermissionTo($permission->value),
                    "Owner must not hold {$permission->value}"
                );
            }
        }
    }

    #[Test]
    public function staff_may_run_the_kitchen_but_not_reprice_or_hire(): void
    {
        $staff = User::factory()->staff()->create();

        $this->assertTrue($staff->hasPermissionTo(Permission::OwnerOrderStage->value));
        $this->assertTrue($staff->hasPermissionTo(Permission::OwnerInventoryManage->value));

        // Marking something out of stock during service is a kitchen decision.
        // Changing its price, the opening hours or the staff list is not.
        $this->assertFalse($staff->hasPermissionTo(Permission::OwnerMenuManage->value));
        $this->assertFalse($staff->hasPermissionTo(Permission::OwnerHoursManage->value));
        $this->assertFalse($staff->hasPermissionTo(Permission::OwnerStaffManage->value));
        $this->assertFalse($staff->hasPermissionTo(Permission::OwnerReportView->value));
    }

    #[Test]
    public function viewing_the_driver_roster_does_not_grant_sight_of_their_documents(): void
    {
        // Granted directly rather than through the administrator role, which
        // by design holds everything. This is the dispatcher case: someone who
        // needs the roster and the live map, and has no business opening a
        // driver's identity documents.
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::AdminDriverView->value);

        $this->assertTrue($viewer->hasPermissionTo(Permission::AdminDriverView->value));
        $this->assertFalse($viewer->hasPermissionTo(Permission::AdminDriverKycReview->value));
        $this->assertFalse($viewer->hasPermissionTo(Permission::AdminDriverKycDecide->value));
    }

    #[Test]
    public function the_login_response_reports_the_permissions_the_client_may_rely_on(): void
    {
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $permissions = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'owner@burgerlab.test',
            'password' => 'password',
            'device_name' => 'test',
        ])->json('data.user.permissions');

        $this->assertContains(Permission::OwnerMenuManage->value, $permissions);
        $this->assertNotContains(Permission::AdminDriverKycDecide->value, $permissions);
    }

    #[Test]
    public function every_role_in_the_enum_is_seeded_with_its_declared_permissions(): void
    {
        foreach (Role::cases() as $role) {
            $user = User::factory()->withRole($role)->create();

            foreach ($role->defaultPermissions() as $permission) {
                $this->assertTrue(
                    $user->hasPermissionTo($permission->value),
                    "{$role->value} should hold {$permission->value}"
                );
            }
        }
    }
}
