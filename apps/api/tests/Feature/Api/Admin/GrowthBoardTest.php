<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Growth and offers as the portal redesign draws it. */
final class GrowthBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_today_codes_by_state_and_who_came_back(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $new = Customer::factory()->create();
        Order::factory()->status(OrderStatus::Delivered)->create(['customer_id' => $new->id, 'placed_at' => now()->subMinutes(30), 'total_centimes' => 1_000_000, 'code_discount_centimes' => 100_000]);
        Order::factory()->status(OrderStatus::Delivered)->create(['placed_at' => now()->subMinutes(20), 'total_centimes' => 1_000_000]);
        $back = Customer::factory()->create();
        Order::factory()->status(OrderStatus::Delivered)->create(['customer_id' => $back->id, 'placed_at' => now()->subDays(45)]);
        Order::factory()->status(OrderStatus::Delivered)->create(['customer_id' => $back->id, 'placed_at' => now()->subDays(40)]);
        $once = Customer::factory()->create();
        Order::factory()->status(OrderStatus::Delivered)->create(['customer_id' => $once->id, 'placed_at' => now()->subDays(50)]);

        DiscountCode::factory()->create(['code' => 'NOEL25', 'active' => true, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(3), 'funded_by' => 'platform']);
        DiscountCode::factory()->create(['code' => 'NEWKIN', 'active' => true, 'starts_at' => now()->addWeek(), 'funded_by' => 'platform']);
        DiscountCode::factory()->create(['code' => 'OLD', 'active' => true, 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay(), 'funded_by' => 'platform']);

        $data = $this->actingAs($admin)->getJson('/api/v1/admin/growth/board')->assertOk()->json('data');

        $this->assertEquals(50.0, $data['today']['promo_share_percent']);
        $this->assertSame(100_000, $data['today']['promo_cost_minor']);
        $this->assertSame(2, $data['today']['new_customers'], 'both of today\'s customers ordered for the first time');
        $this->assertSame(2, $data['today']['came_back_of']);
        $this->assertEquals(50.0, $data['today']['came_back_percent']);
        $this->assertSame(['live' => 1, 'scheduled' => 1, 'ended' => 1], $data['code_counts']);
        $this->assertSame('NOEL25', $data['codes'][0]['code']);
        $this->assertSame('NEWKIN', $this->actingAs($admin)->getJson('/api/v1/admin/growth/board?codes=scheduled')->json('data.codes.0.code'));
    }
}
