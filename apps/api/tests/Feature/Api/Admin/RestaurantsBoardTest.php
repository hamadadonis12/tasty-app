<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Restaurants as the portal redesign lists them: state now, health, rating, sales. */
final class RestaurantsBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_what_each_restaurant_is_doing_and_its_health(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $open = Restaurant::factory()->create(['name' => 'Pizza Kin', 'rating_count' => 10, 'rating_total' => 45]);
        $branch = Branch::factory()->create(['restaurant_id' => $open->id]);
        foreach (range(0, 6) as $d) {
            BranchHour::factory()->on($d, '00:00:00', '23:59:00')->create(['branch_id' => $branch->id]);
        }
        Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $branch->id, 'placed_at' => now()->subMinutes(30), 'accepted_at' => now()->subMinutes(29),
            'ready_at' => now()->subMinutes(15), 'estimated_ready_at' => now()->subMinutes(10),
        ]);
        $busy = Restaurant::factory()->create(['name' => 'Burger Bros']);
        $busyBranch = Branch::factory()->create(['restaurant_id' => $busy->id, 'busy_extra_minutes' => 15, 'busy_until' => now()->addHour(), 'busy_started_at' => now()]);
        foreach (range(0, 6) as $d) {
            BranchHour::factory()->on($d, '00:00:00', '23:59:00')->create(['branch_id' => $busyBranch->id]);
        }
        Restaurant::factory()->create(['name' => 'New One', 'status' => 'pending', 'setup_submitted_at' => now()]);

        $data = $this->actingAs($admin)->getJson('/api/v1/admin/restaurants/board')->assertOk()->json('data');
        $rows = collect($data['rows'])->keyBy('name');

        $this->assertSame('open', $rows['Pizza Kin']['now']);
        // Quick acceptance, ready on time, nothing cancelled, 4.5 stars: (1 + 1 + 1 + 0.9) / 4.
        $this->assertSame(98, $rows['Pizza Kin']['health']);
        $this->assertEquals(4.5, $rows['Pizza Kin']['rating']);
        $this->assertSame('busy', $rows['Burger Bros']['now']);
        $this->assertSame(15, $rows['Burger Bros']['busy_minutes']);
        $this->assertSame('pending', $rows['New One']['now']);
        $this->assertSame(1, $data['pipeline']['ready']);
        $this->assertSame(1, $data['counts']['busy']);

        $this->assertCount(1, $this->actingAs($admin)->getJson('/api/v1/admin/restaurants/board?view=busy')->json('data.rows'));
    }
}
