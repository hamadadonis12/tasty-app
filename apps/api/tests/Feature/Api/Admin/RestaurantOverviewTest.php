<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\CommissionRule;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantDocument;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** One restaurant's overview, as the portal redesign draws it. */
final class RestaurantOverviewTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_the_week_the_business_the_branches_and_what_to_watch(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create(['name' => 'Pizza Kin']);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        foreach (range(0, 6) as $d) {
            BranchHour::factory()->on($d, '00:00:00', '23:59:00')->create(['branch_id' => $branch->id]);
        }
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $branch->id, 'placed_at' => now()->subMinutes(30), 'accepted_at' => now()->subMinutes(29),
            'ready_at' => now()->subMinutes(15), 'estimated_ready_at' => now()->subMinutes(10), 'total_centimes' => 1_000_000,
        ]);
        Order::factory()->status(OrderStatus::Cancelled)->create(['branch_id' => $branch->id, 'placed_at' => now()->subMinutes(20)]);
        Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $branch->id, 'placed_at' => now()->subDays(8), 'total_centimes' => 500_000]);

        RestaurantDocument::factory()->create(['restaurant_id' => $restaurant->id, 'type' => 'rccm', 'reference' => 'CD/KIN/RCCM/24-B-01234', 'status' => 'approved']);
        RestaurantDocument::factory()->create(['restaurant_id' => $restaurant->id, 'type' => 'nif', 'status' => 'pending']);
        CommissionRule::factory()->create(['restaurant_id' => $restaurant->id, 'percent_bps' => 1500, 'fixed_minor' => 0, 'effective_from' => now()->subMonth()]);
        $owner = User::factory()->create(['name' => 'Patrick Mbala', 'phone' => '+243812345678']);
        RestaurantUser::factory()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id, 'role' => 'owner']);
        RestaurantUser::factory()->create(['restaurant_id' => $restaurant->id, 'role' => 'staff']);
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Margherita', 'image_path' => 'x.jpg']);
        MenuItem::factory()->create(['menu_category_id' => $category->id]);
        BranchMenuItem::factory()->create(['branch_id' => $branch->id, 'menu_item_id' => $item->id, 'out_of_stock_until' => now()->addHours(2)]);

        $data = $this->actingAs($admin)->getJson("/api/v1/admin/restaurants/{$restaurant->public_id}/overview")->assertOk()->json('data');

        $this->assertSame(2, $data['week']['orders']);
        $this->assertSame(1, $data['week']['orders_before']);
        $this->assertSame(1_000_000, $data['week']['sales_minor']);
        $this->assertSame(500_000, $data['week']['sales_before_minor']);
        $this->assertEquals(50.0, $data['week']['cancelled_percent']);
        $this->assertEquals(100.0, $data['week']['ready_on_time_percent']);
        $this->assertSame(60, $data['week']['accept_seconds']);
        $this->assertCount(7, $data['week']['by_day']);
        $this->assertSame('CD/KIN/RCCM/24-B-01234', $data['business']['rccm']);
        $this->assertEquals(15.0, $data['business']['commission']['percent']);
        $this->assertSame('open', $data['branches'][0]['now']);
        $this->assertSame(2, $data['branches'][0]['orders_today']);
        $this->assertSame(2, $data['menu']['dishes']);
        $this->assertSame(1, $data['menu']['with_photos']);
        $this->assertSame([['item' => 'Margherita', 'branch' => 'Gombe']], $data['menu']['sold_out']);
        $this->assertSame('Patrick Mbala', $data['people']['owner']);
        $this->assertSame(1, $data['people']['staff']);
        $this->assertSame('open', $data['now']);
        $this->assertIsInt($data['health']);
        $this->assertStringEndsWith('5678', (string) $data['owner_phone_masked']);
        $this->assertStringNotContainsString('812345', (string) $data['owner_phone_masked']);
        $kinds = array_column($data['watch'], 'kind');
        $this->assertContains('document_to_check', $kinds);
        $this->assertContains('no_contract', $kinds);
    }

    #[Test]
    public function the_owner_number_is_shown_only_on_request_and_audited(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->create(['phone' => '+243812345678']);
        RestaurantUser::factory()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id, 'role' => 'owner']);

        $this->actingAs($admin)->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/owner-phone")
            ->assertOk()->assertJsonPath('data.phone', '+243812345678');
        $this->assertSame(1, AuditLog::where('action', 'contact.phone_revealed')->count());
    }

    #[Test]
    public function a_customer_cannot_read_it(): void
    {
        $this->seedRoles();
        $restaurant = Restaurant::factory()->create();
        $this->actingAs(User::factory()->create())->getJson("/api/v1/admin/restaurants/{$restaurant->public_id}/overview")->assertForbidden();
    }
}
