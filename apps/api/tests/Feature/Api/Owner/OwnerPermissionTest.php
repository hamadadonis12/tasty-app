<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Owner;

use App\Domain\Accounts\Permission;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a member of staff may do, as opposed to what their branch membership
 * happens to let them reach.
 *
 * Before this, the owner endpoints checked only that the caller belonged to
 * the branch. Kitchen staff - who have no hours permission - could rewrite the
 * weekly schedule and close the branch, and every order screen ignored the
 * order permissions entirely.
 */
final class OwnerPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Branch $branch;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $this->restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id]);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->owner->id]);

        $this->staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->staff->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function hours(): array
    {
        return ['hours' => [['weekday' => 1, 'opens_at' => '09:00', 'closes_at' => '17:00']]];
    }

    #[Test]
    public function staff_cannot_change_the_opening_hours(): void
    {
        $this->actingAs($this->staff)
            ->putJson("/api/v1/owner/branches/{$this->branch->public_id}/hours", $this->hours())
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->assertSame(0, $this->branch->hours()->count());
    }

    #[Test]
    public function staff_cannot_close_the_branch_or_reopen_it(): void
    {
        $this->actingAs($this->staff)
            ->postJson("/api/v1/owner/branches/{$this->branch->public_id}/closures", ['reason' => 'Gas leak'])
            ->assertStatus(403);

        $this->assertSame(0, BranchClosure::count());

        $closure = BranchClosure::create([
            'branch_id' => $this->branch->id, 'starts_at' => now(), 'reason' => 'Owner closed it',
            'created_by' => $this->owner->id,
        ]);

        $this->actingAs($this->staff)
            ->postJson("/api/v1/owner/branches/{$this->branch->public_id}/closures/{$closure->public_id}/end")
            ->assertStatus(403);

        $this->assertNull($closure->fresh()->ends_at);
    }

    #[Test]
    public function the_owner_still_can(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/owner/branches/{$this->branch->public_id}/hours", $this->hours())
            ->assertOk();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/owner/branches/{$this->branch->public_id}/closures", ['reason' => 'Holiday'])
            ->assertCreated();
    }

    #[Test]
    public function staff_can_still_read_the_hours(): void
    {
        $this->actingAs($this->staff)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/hours")
            ->assertOk();
    }

    #[Test]
    public function an_account_without_the_order_permissions_cannot_see_or_move_orders(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->branch->id]);

        // A member of the branch whose role was narrowed: still a member, so
        // still able to reach the branch, but no longer allowed its orders.
        $this->staff->revokePermissionTo(Permission::OwnerOrderView->value);
        $this->staff->revokePermissionTo(Permission::OwnerOrderStage->value);
        $this->staff->roles()->detach();
        $this->staff->givePermissionTo(Permission::OwnerBranchView->value);

        $this->actingAs($this->staff)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders")
            ->assertStatus(403);

        $this->actingAs($this->staff)
            ->getJson('/api/v1/owner/branches/all/orders')
            ->assertStatus(403);

        $this->actingAs($this->staff)
            ->getJson("/api/v1/owner/orders/{$order->public_id}")
            ->assertStatus(403);

        $this->actingAs($this->staff)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])
            ->assertStatus(403);

        $this->assertSame('placed', $order->fresh()->status->value);
    }

    #[Test]
    public function an_account_without_the_branch_permission_cannot_read_the_dashboard(): void
    {
        $this->staff->roles()->detach();

        $this->actingAs($this->staff)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/dashboard")
            ->assertStatus(403);

        $this->actingAs($this->staff)
            ->getJson('/api/v1/owner/branches/all/dashboard')
            ->assertStatus(403);
    }

    #[Test]
    public function a_branch_elsewhere_is_still_not_found_rather_than_forbidden(): void
    {
        $elsewhere = Branch::factory()->create();

        $this->actingAs($this->staff)
            ->putJson("/api/v1/owner/branches/{$elsewhere->public_id}/hours", $this->hours())
            ->assertStatus(404);
    }

    #[Test]
    public function staff_keep_everything_their_role_does_include(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->staff)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/dashboard")->assertOk();
        $this->actingAs($this->staff)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders")->assertOk();
        $this->actingAs($this->staff)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk();
        $this->actingAs($this->staff)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])
            ->assertOk();
    }

    #[Test]
    public function the_dashboard_counts_today_from_kinshasa_midnight(): void
    {
        // 23:30 UTC on the 20th is 00:30 on the 21st in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-09-21 08:00:00', 'UTC'));

        Order::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => 'delivered',
            'delivered_at' => Carbon::parse('2026-09-20 23:30:00', 'UTC'),
            'total_centimes' => 500000,
        ]);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/dashboard")
            ->assertOk()
            ->assertJsonPath('data.delivered_today', 1)
            ->assertJsonPath('data.revenue_today_centimes', 500000);
    }
}
