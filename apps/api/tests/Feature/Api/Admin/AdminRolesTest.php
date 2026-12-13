<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Cities\AdminCityScope;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Models\AdministratorRole;
use App\Models\AuditLog;
use App\Models\City;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Administrator roles: named sets of permissions, and the Team page's API
 * (tracker B1).
 */
final class AdminRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->super = User::factory()->admin()->create(['name' => 'Aline Super']);
    }

    private function as(User $user): self
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($user);
    }

    private function roleId(AdminRole $role): string
    {
        return AdministratorRole::query()->where('key', $role->value)->value('public_id');
    }

    #[Test]
    public function every_permission_is_in_a_ready_made_role_or_kept_for_super_admin_on_purpose(): void
    {
        foreach (Permission::administrative() as $permission) {
            $this->assertNotSame('own', $permission->area(), "{$permission->value} needs an area for the role editor.");

            $inARole = collect(AdminRole::cases())
                ->reject(fn (AdminRole $r): bool => $r === AdminRole::SuperAdmin)
                ->contains(fn (AdminRole $r): bool => in_array($permission, $r->permissions(), true));

            $this->assertTrue(
                $inARole || in_array($permission, AdminRole::SUPER_ADMIN_ONLY, true),
                "{$permission->value}: put it in a ready-made role in AdminRole, or in SUPER_ADMIN_ONLY.",
            );
        }
    }

    #[Test]
    public function a_support_agent_cannot_reveal_numbers_and_refunds_only_up_to_the_support_limit(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->assertTrue($agent->hasPermissionTo(Permission::AdminSupportRefund->value));
        $this->assertFalse($agent->hasPermissionTo(Permission::AdminContactReveal->value));
        // Finance's permission is what lifts the refund cap.
        $this->assertFalse($agent->hasPermissionTo(Permission::AdminFinanceManage->value));

        $order = Order::factory()->create();
        $this->as($agent)->postJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")->assertForbidden();
        $this->as($agent)->getJson('/api/v1/admin/orders')->assertOk();
        $this->as($agent)->getJson('/api/v1/admin/network')->assertForbidden();
    }

    #[Test]
    public function the_team_lists_administrators_with_roles_cities_sign_in_and_two_step_login(): void
    {
        $lubumbashi = City::factory()->create(['name' => 'Lubumbashi']);
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create(['name' => 'Bea Agent']);
        app(AdminCityScope::class)->limit($agent, [(int) $lubumbashi->id], null);
        User::factory()->owner()->create();

        $team = $this->as($this->super)->getJson('/api/v1/admin/team')->assertOk()->json('data');

        $this->assertSame(['Aline Super', 'Bea Agent'], collect($team)->pluck('name')->all());
        $this->assertSame('super_admin', $team[0]['roles'][0]['key']);
        $this->assertTrue($team[0]['is_you']);
        $this->assertSame([['id' => $lubumbashi->public_id, 'name' => 'Lubumbashi']], $team[1]['cities']);
        $this->assertNull($team[1]['last_sign_in_at']);
        $this->assertFalse($team[1]['two_factor_enabled']);

        $this->as($agent)->getJson('/api/v1/admin/team')->assertForbidden();
    }

    #[Test]
    public function the_role_editor_gets_every_permission_grouped_with_a_plain_description(): void
    {
        $data = $this->as($this->super)->getJson('/api/v1/admin/team/roles', ['Accept-Language' => 'en'])->assertOk()->json('data');

        $this->assertCount(count(AdminRole::cases()), $data['roles']);
        $this->assertSame('Super admin', $data['roles'][0]['name']);
        $names = collect($data['areas'])->flatMap(fn (array $a) => collect($a['permissions'])->pluck('name'))->all();
        $this->assertEqualsCanonicalizing(array_map(fn (Permission $p): string => $p->value, Permission::administrative()), $names);
        $this->assertSame('See a customer\'s or driver\'s full phone number', collect($data['areas'])->flatMap(fn ($a) => $a['permissions'])->firstWhere('name', 'admin.contact.reveal')['description']);

        // In French too.
        $fr = $this->as($this->super)->getJson('/api/v1/admin/team/roles', ['Accept-Language' => 'fr'])->json('data.roles.1.name');
        $this->assertSame('Répartiteur des opérations', $fr);
    }

    #[Test]
    public function an_administrator_is_invited_with_roles_and_cities_and_gets_only_those(): void
    {
        $lubumbashi = City::factory()->create();

        $created = $this->as($this->super)->postJson('/api/v1/admin/administrators', [
            'name' => 'Carl City', 'email' => 'carl@tastylife.test',
            'roles' => [$this->roleId(AdminRole::CityManager)],
            'cities' => [$lubumbashi->public_id],
        ])->assertCreated();

        $carl = User::where('public_id', $created->json('data.id'))->sole();
        $this->assertTrue($carl->isAdmin());
        $this->assertTrue($carl->hasPermissionTo(Permission::AdminDriverKycDecide->value));
        $this->assertFalse($carl->hasPermissionTo(Permission::AdminAdministratorManage->value));
        $this->assertSame([(int) $lubumbashi->id], app(AdminCityScope::class)->cityIds($carl));
        $this->assertTrue(AuditLog::where('action', 'admin.access_changed')->where('subject_id', $carl->id)->exists());
    }

    #[Test]
    public function roles_and_cities_are_changed_together_and_audited(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $city = City::factory()->create();

        $this->as($this->super)->putJson("/api/v1/admin/team/members/{$agent->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::Finance)],
            'cities' => [$city->public_id],
        ])->assertNoContent();

        $agent = $agent->fresh();
        $this->assertTrue($agent->hasPermissionTo(Permission::AdminFinanceManage->value));
        $this->assertFalse($agent->hasPermissionTo(Permission::AdminSupportManage->value));
        $this->assertTrue($agent->isAdmin(), 'The account type stays.');

        $log = AuditLog::where('action', 'admin.access_changed')->sole();
        $this->assertSame(['support_agent'], $log->before['roles']);
        $this->assertSame(['finance'], $log->after['roles']);
        $this->assertSame([(int) $city->id], $log->after['city_ids']);
    }

    #[Test]
    public function nobody_can_give_a_role_holding_permissions_they_do_not_have(): void
    {
        // May manage the team, but is not a Super admin.
        $manager = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $manager->givePermissionTo(Permission::AdminAdministratorManage->value);
        $friend = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->as($manager)->putJson("/api/v1/admin/team/members/{$friend->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::SuperAdmin)], 'cities' => [],
        ])->assertForbidden();
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$manager->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::SuperAdmin)], 'cities' => [],
        ])->assertForbidden();
        // Nor take Super admin away from someone.
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$this->super->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::SupportAgent)], 'cities' => [],
        ])->assertForbidden();
        // Nor write a role with more than they hold.
        $this->as($manager)->postJson('/api/v1/admin/team/roles', [
            'name' => 'Sneaky', 'permissions' => [Permission::AdminNetworkManage->value],
        ])->assertForbidden();

        $this->assertFalse($friend->fresh()->hasRole(AdminRole::SuperAdmin->roleName()));
        $this->assertTrue($this->super->fresh()->hasRole(AdminRole::SuperAdmin->roleName()));
    }

    #[Test]
    public function a_super_admin_cannot_drop_their_own_super_admin_and_the_last_one_stays(): void
    {
        $this->as($this->super)->putJson("/api/v1/admin/team/members/{$this->super->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::Auditor)], 'cities' => [],
        ])->assertForbidden();

        // A second Super admin cannot remove, stop or demote the last other one...
        $second = User::factory()->admin()->create();
        $this->super->suspend('On leave');

        $this->as($second)->putJson("/api/v1/admin/team/members/{$this->super->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::Auditor)], 'cities' => [],
        ])->assertNoContent();

        // ...now $second is the only active one; a third Super admin cannot stop or remove them.
        $third = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $third->givePermissionTo(Permission::AdminAdministratorManage->value);
        foreach (Permission::administrative() as $p) {
            $third->givePermissionTo($p->value);
        }
        $this->as($third)->postJson("/api/v1/admin/accounts/{$second->public_id}/suspend", ['reason' => 'Try'])->assertForbidden();
        $this->as($third)->deleteJson("/api/v1/admin/administrators/{$second->public_id}", ['reason' => 'Try'])->assertForbidden();
        $this->as($third)->putJson("/api/v1/admin/team/members/{$second->public_id}/access", [
            'roles' => [$this->roleId(AdminRole::Auditor)], 'cities' => [],
        ])->assertForbidden();

        $this->assertFalse($second->fresh()->isSuspended());
        $this->assertTrue($second->fresh()->hasRole(AdminRole::SuperAdmin->roleName()));
    }

    #[Test]
    public function removing_an_administrator_takes_their_roles_and_cities_with_it(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        app(AdminCityScope::class)->limit($agent, [(int) City::factory()->create()->id], null);

        $this->as($this->super)->deleteJson("/api/v1/admin/administrators/{$agent->public_id}", ['reason' => 'Left'])->assertNoContent();

        $agent = $agent->fresh();
        $this->assertFalse($agent->isAdmin());
        $this->assertSame([], $agent->getRoleNames()->all());
        $this->assertFalse($agent->hasPermissionTo(Permission::AdminSupportManage->value));
        $this->assertSame(0, DB::table('admin_cities')->where('user_id', $agent->id)->count());
    }

    #[Test]
    public function a_custom_role_is_made_edited_and_deleted_once_nobody_holds_it(): void
    {
        $id = $this->as($this->super)->postJson('/api/v1/admin/team/roles', [
            'name' => 'Night desk', 'description' => 'Evenings only',
            'permissions' => [Permission::AdminOrderView->value, Permission::AdminDeliveryView->value],
        ])->assertCreated()->assertJsonPath('data.system', false)->json('data.id');

        $this->as($this->super)->patchJson("/api/v1/admin/team/roles/{$id}", [
            'name' => 'Night desk', 'permissions' => [Permission::AdminOrderView->value, Permission::AdminDeliveryIntervene->value],
        ])->assertOk()->assertJsonPath('data.permissions', [Permission::AdminDeliveryIntervene->value, Permission::AdminOrderView->value]);

        $night = User::factory()->adminWith()->create();
        $this->as($this->super)->putJson("/api/v1/admin/team/members/{$night->public_id}/access", ['roles' => [$id], 'cities' => []])->assertNoContent();
        $this->assertTrue($night->fresh()->hasPermissionTo(Permission::AdminDeliveryIntervene->value));

        $this->as($this->super)->deleteJson("/api/v1/admin/team/roles/{$id}")->assertStatus(422);

        $this->as($this->super)->putJson("/api/v1/admin/team/members/{$night->public_id}/access", ['roles' => [], 'cities' => []])->assertNoContent();
        $this->as($this->super)->deleteJson("/api/v1/admin/team/roles/{$id}")->assertNoContent();

        $this->assertSame(['admin_role.created', 'admin_role.updated', 'admin_role.deleted'],
            AuditLog::where('action', 'like', 'admin_role.%')->orderBy('id')->pluck('action')->all());

        // The same name twice is refused; ready-made roles are fixed.
        $this->as($this->super)->postJson('/api/v1/admin/team/roles', ['name' => 'Finance', 'permissions' => [Permission::AdminOrderView->value]])->assertStatus(422);
        $this->as($this->super)->patchJson('/api/v1/admin/team/roles/'.$this->roleId(AdminRole::Finance), ['name' => 'Money', 'permissions' => [Permission::AdminOrderView->value]])->assertForbidden();
        // Only administrative permissions.
        $this->as($this->super)->postJson('/api/v1/admin/team/roles', ['name' => 'Kitchen', 'permissions' => ['owner.menu.manage']])->assertStatus(422);
    }

    #[Test]
    public function someone_limited_to_cities_can_only_give_their_own_cities(): void
    {
        $kin = City::query()->where('is_default', true)->firstOrFail();
        $lub = City::factory()->create();
        $manager = User::factory()->admin()->create();
        app(AdminCityScope::class)->limit($manager, [(int) $lub->id], null);
        $new = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        app(AdminCityScope::class)->limit($new, [(int) $lub->id], null);

        // Every city, or a city that is not theirs: refused.
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$new->public_id}/access", ['roles' => [$this->roleId(AdminRole::SupportAgent)], 'cities' => []])->assertForbidden();
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$new->public_id}/access", ['roles' => [$this->roleId(AdminRole::SupportAgent)], 'cities' => [$kin->public_id]])->assertForbidden();
        // Their own: fine.
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$new->public_id}/access", ['roles' => [$this->roleId(AdminRole::Auditor)], 'cities' => [$lub->public_id]])->assertNoContent();
        // Someone who works everywhere is not theirs to change.
        $this->as($manager)->putJson("/api/v1/admin/team/members/{$this->super->public_id}/access", ['roles' => [$this->roleId(AdminRole::SuperAdmin)], 'cities' => [$lub->public_id]])->assertForbidden();
    }

    #[Test]
    public function the_profile_names_the_roles_and_cities_for_the_console(): void
    {
        $this->as($this->super)->getJson('/api/v1/auth/me', ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.user.role', 'tastylife_admin')
            ->assertJsonPath('data.user.admin_roles', ['Super admin'])
            ->assertJsonPath('data.user.admin_cities', []);
    }

    #[Test]
    public function seeding_again_keeps_a_teams_own_roles_and_who_holds_what(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $this->as($this->super)->postJson('/api/v1/admin/team/roles', ['name' => 'Night desk', 'permissions' => [Permission::AdminOrderView->value]])->assertCreated();

        (new RolesAndPermissionsSeeder)->run();

        $this->assertTrue(AdministratorRole::query()->where('name', 'Night desk')->exists());
        $this->assertTrue($agent->fresh()->hasRole(AdminRole::SupportAgent->roleName()));
        $this->assertSame(count(AdminRole::cases()), AdministratorRole::query()->where('is_system', true)->count());
    }

    #[Test]
    public function managing_administrators_through_a_custom_role_does_not_reach_a_super_admin(): void
    {
        // Security review: holding "manage administrators" through a custom
        // role was refused when changing a Super admin's roles, but could
        // still stop them, sign them out, reset their two-factor or take the
        // administrator role away through the accounts endpoints.
        $id = $this->as($this->super)->postJson('/api/v1/admin/team/roles', [
            'name' => 'Team desk', 'permissions' => [Permission::AdminAdministratorManage->value, Permission::AdminOrderView->value],
        ])->assertCreated()->json('data.id');
        $desk = User::factory()->adminWith()->create();
        $this->as($this->super)->putJson("/api/v1/admin/team/members/{$desk->public_id}/access", ['roles' => [$id], 'cities' => []])->assertNoContent();
        // A second Super admin, so "the last one" is not why it is refused.
        $other = User::factory()->admin()->create();

        $this->as($desk)->postJson("/api/v1/admin/accounts/{$other->public_id}/suspend", ['reason' => 'Taking over'])->assertForbidden();
        $this->as($desk)->postJson("/api/v1/admin/accounts/{$other->public_id}/two-factor/reset", ['reason' => 'Taking over'])->assertForbidden();
        $this->as($desk)->postJson("/api/v1/admin/accounts/{$other->public_id}/sign-out-everywhere", ['reason' => 'Taking over'])->assertForbidden();
        $this->as($desk)->deleteJson("/api/v1/admin/administrators/{$other->public_id}", ['reason' => 'Taking over'])->assertForbidden();
        $this->assertTrue($other->fresh()->hasRole(AdminRole::SuperAdmin->roleName()));
        $this->assertNull($other->fresh()->suspended_at);

        // Someone who holds no more than they do is still theirs to manage.
        $agent = User::factory()->adminWith()->create();
        $this->as($desk)->postJson("/api/v1/admin/accounts/{$agent->public_id}/sign-out-everywhere", ['reason' => 'Lost laptop'])->assertNoContent();
        // And a Super admin still manages everyone.
        $this->as($this->super)->postJson("/api/v1/admin/accounts/{$desk->public_id}/sign-out-everywhere", ['reason' => 'Lost laptop'])->assertNoContent();
    }

    #[Test]
    public function an_administrator_limited_to_cities_cannot_stop_one_who_works_everywhere(): void
    {
        $lub = City::factory()->create();
        $manager = User::factory()->admin()->create();
        app(AdminCityScope::class)->limit($manager, [(int) $lub->id], null);
        $everywhere = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->as($manager)->postJson("/api/v1/admin/accounts/{$everywhere->public_id}/suspend", ['reason' => 'Not mine'])->assertForbidden();
        $this->assertNull($everywhere->fresh()->suspended_at);
    }
}
