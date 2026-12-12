<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Customer;

use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\RealtimeTransport;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tracking (package "After ordering", item 1): the time of each step on the
 * customer's order, and the map told at once when the driver moves.
 */
final class OrderTimelineAndLiveMapTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{channel: string, type: string, payload: array<string, mixed>}> */
    private array $pushed = [];

    private User $customerUser;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $pushed = &$this->pushed;
        $this->app->instance(RealtimeTransport::class, new class($pushed) implements RealtimeTransport
        {
            /** @param  list<array<string, mixed>>  $pushed */
            public function __construct(private array &$pushed) {}

            public function publish(string $channel, string $type, array $payload): void
            {
                $this->pushed[] = ['channel' => $channel, 'type' => $type, 'payload' => $payload];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'memory';
            }
        });
        $this->app->forgetInstance(EventBus::class);

        $this->customerUser = User::factory()->create();
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id]);
    }

    #[Test]
    public function the_order_says_when_each_step_happened(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'preparing']);
        $placed = now()->subMinutes(20)->startOfSecond();

        foreach ([['placed', 0], ['accepted', 3], ['preparing', 5]] as [$status, $after]) {
            OrderEvent::create([
                'order_id' => $order->id,
                'to_status' => $status,
                'actor_type' => 'system',
                'occurred_at' => $placed->copy()->addMinutes($after),
            ]);
        }

        $response = $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk();

        $this->assertSame(['placed', 'accepted', 'preparing'], array_column($response->json('data.status_history'), 'status'));
        $this->assertSame($placed->copy()->addMinutes(3)->toIso8601String(), $response->json('data.status_history.1.at'));

        // The tracking answer carries it too, so the timeline fills in on
        // every check without reading the receipt again.
        $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$order->public_id}/tracking")->assertOk()
            ->assertJsonPath('data.order.status_history.2.status', 'preparing');
    }

    #[Test]
    public function an_order_without_history_falls_back_to_its_placed_time(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'placed', 'placed_at' => now()->subMinute()]);

        $this->actingAs($this->customerUser)->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.status_history.0.status', 'placed');
    }

    #[Test]
    public function the_customer_is_nudged_when_the_driver_carrying_their_order_moves(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'picked_up']);
        $delivery = Delivery::factory()->forOrder($order)->create(['driver_id' => $driver->id, 'stage' => DeliveryStage::ToCustomer]);

        $this->actingAs($driver->user)->postJson('/api/v1/driver/location', ['lat' => -4.3220, 'lng' => 15.3040, 'accuracy_m' => 8])->assertOk();

        $nudges = array_values(array_filter($this->pushed, fn (array $p): bool => $p['type'] === 'driver.location'));
        $this->assertCount(1, $nudges);
        $this->assertSame("customer.{$this->customer->id}", $nudges[0]['channel']);
        // Identifiers only: the position itself is read from the tracking API.
        $this->assertSame(['order_id' => $order->public_id, 'delivery_id' => $delivery->public_id], $nudges[0]['payload']);
    }

    #[Test]
    public function nobody_is_nudged_by_a_driver_with_no_delivery_under_way(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => 'delivered']);
        Delivery::factory()->forOrder($order)->create(['driver_id' => $driver->id, 'stage' => DeliveryStage::Delivered, 'delivered_at' => now()]);

        $this->actingAs($driver->user)->postJson('/api/v1/driver/location', ['lat' => -4.3220, 'lng' => 15.3040, 'accuracy_m' => 8])->assertOk();

        $this->assertSame([], array_values(array_filter($this->pushed, fn (array $p): bool => $p['type'] === 'driver.location')));
    }
}
