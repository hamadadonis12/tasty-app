<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Settlements\Commission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\FleetPartner;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The admin order page of the portal redesign: steps, people, the driver's
 * distance left and the money split, in one read.
 */
final class OrderOverviewTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_gives_the_steps_people_and_money_split(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $order = Order::factory()->status(OrderStatus::PickedUp)->create([
            'placed_at' => now()->subMinutes(30), 'accepted_at' => now()->subMinutes(29), 'ready_at' => now()->subMinutes(15),
        ]);
        app(Commission::class)->addRule($order->branch->restaurant, 1500, 0, 'CDF', now()->subYear(), $admin);

        $company = FleetPartner::factory()->create(['name' => 'Kin Express']);
        $driver = Driver::factory()->readyInGombe()->create(['fleet_partner_id' => $company->id, 'managed_by' => 'fleet']);
        Delivery::factory()->forOrder($order)->carriedBy($driver, DeliveryStage::ToCustomer)->create([
            'picked_up_at' => now()->subMinutes(10), 'payout_centimes' => 250000, 'dropoff_eta_at' => now()->subMinutes(30),
        ]);

        $data = $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$order->public_id}/overview")->assertOk()->json('data');

        $this->assertSame(['placed', 'accepted', 'ready', 'picked_up', 'delivered'], array_column($data['steps'], 'key'));
        $this->assertNull($data['steps'][4]['at']);
        $this->assertSame('Kin Express', $data['people']['driver']['company']);
        $this->assertStringContainsString('•', (string) $data['people']['customer']['phone']);
        $this->assertSame(20, $data['late_minutes']);

        $money = $data['money'];
        $subtotal = (int) $order->subtotal_centimes;
        $this->assertEquals(15, $money['commission_percent']);
        $this->assertSame($subtotal - intdiv($subtotal * 1500 + 5000, 10000), $money['restaurant_gets']);
        $this->assertSame(250000, $money['driver_gets']);
        $this->assertSame((int) $order->total_centimes - $money['restaurant_gets'] - 250000, $money['tastylife_keeps']);
    }

    #[Test]
    public function it_needs_the_order_permission(): void
    {
        $this->seedRoles();
        $order = Order::factory()->create();
        $this->actingAs(User::factory()->create())->getJson("/api/v1/admin/orders/{$order->public_id}/overview")->assertForbidden();
    }
}
