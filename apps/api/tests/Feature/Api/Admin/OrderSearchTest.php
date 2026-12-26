<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Orders\AdminOrderSearch;
use App\Application\Reporting\LiveOperationsBoard;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\FleetPartner;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Support finding any order (audit NF-135).
 */
final class OrderSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create(['name' => 'Grace Ops']);
    }

    #[Test]
    public function the_list_shows_each_orders_driver_progress_and_problem_with_view_counts(): void
    {
        // Waiting 12 minutes for a driver.
        $waiting = Order::factory()->ready()->create();
        Delivery::factory()->forOrder($waiting)->create(['stage' => DeliveryStage::OfferPending, 'created_at' => now()->subMinutes(12)]);
        // On the way, with a company driver, on time.
        $moving = Order::factory()->status(OrderStatus::PickedUp)->create();
        $company = FleetPartner::factory()->create(['name' => 'Kin Express']);
        $driver = Driver::factory()->readyInGombe()->create(['fleet_partner_id' => $company->id, 'managed_by' => 'fleet']);
        $driver->user->update(['name' => 'Jean Mukendi']);
        Delivery::factory()->forOrder($moving)->carriedBy($driver, DeliveryStage::ToCustomer)->create(['dropoff_eta_at' => now()->addMinutes(10)]);
        // Cancelled.
        Order::factory()->status(OrderStatus::Cancelled)->create();

        $rows = collect($this->actingAs($this->admin)->getJson('/api/v1/admin/orders')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['kind' => 'no_driver', 'minutes' => 12], $rows[$waiting->public_id]['flag']);
        $this->assertSame(['name' => 'Jean M.', 'company' => 'Kin Express'], $rows[$moving->public_id]['driver']);
        $this->assertSame(82, $rows[$moving->public_id]['progress']);
        $this->assertNull($rows[$moving->public_id]['flag']);

        $views = $this->actingAs($this->admin)->getJson('/api/v1/admin/orders/views')->assertOk()->json('data.counts');
        $this->assertSame(['all' => 3, 'live' => 2, 'late' => 1, 'no_driver' => 1, 'cancelled' => 1, 'refunds' => 0], $views);

        // "Late" uses the live map's thresholds.
        $this->assertSame(LiveOperationsBoard::NO_DRIVER_AFTER_MINUTES, AdminOrderSearch::NO_DRIVER_AFTER_MINUTES);
        $this->assertSame(Delivery::STUCK_AFTER_MINUTES, AdminOrderSearch::STUCK_AFTER_MINUTES);

        $late = $this->actingAs($this->admin)->getJson('/api/v1/admin/orders?view=late')->assertOk()->json('data');
        $this->assertSame([$waiting->public_id], array_column($late, 'id'));
    }

    #[Test]
    public function support_finds_an_order_by_reference(): void
    {
        $order = Order::factory()->create();
        Order::factory()->count(2)->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q='.urlencode(substr($order->reference, 0, 8)))
            ->assertOk()
            ->assertJsonPath('data.0.id', $order->public_id)
            ->assertJsonPath('data.0.reference', $order->reference);
    }

    #[Test]
    public function support_finds_an_order_by_customer_phone_written_as_people_write_it(): void
    {
        $customer = Customer::factory()->create(['phone' => '+243891234567', 'name' => 'Didier M']);
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        Order::factory()->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q='.urlencode('089 123 4567'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $order->public_id);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q=didier')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_name', 'Didier M');
    }

    #[Test]
    public function the_detail_says_who_cancelled_and_why(): void
    {
        $order = Order::factory()->create([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => 'Out of chicken',
        ]);
        OrderEvent::create([
            'order_id' => $order->id,
            'from_status' => 'placed',
            'to_status' => 'cancelled',
            'actor_type' => 'user',
            'actor_id' => $this->admin->id,
            'reason' => 'Out of chicken',
            'occurred_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/orders/{$order->public_id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Out of chicken')
            ->assertJsonPath('data.events.0.by_name', 'Grace Ops')
            ->assertJsonStructure(['data' => ['items', 'customer' => ['name', 'phone'], 'delivery_area', 'payment_state', 'deliveries']]);
    }

    #[Test]
    public function people_without_the_permission_cannot_search(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/admin/orders')
            ->assertForbidden();
    }

    #[Test]
    public function a_wildcard_is_searched_for_literally(): void
    {
        Order::factory()->count(2)->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
