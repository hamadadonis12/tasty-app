<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendPushNotification;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Your driver is close" (HungerStation plan D1): once per delivery, when
 * the driver carrying it comes within about 500 m of the drop-off.
 */
final class DriverNearbyTest extends TestCase
{
    use RefreshDatabase;

    /** The customer's door. The driver starts about 1.8 km away, in Gombe. */
    private const DOOR = [-4.3300, 15.3100];

    private Driver $driver;

    private Customer $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();

        $this->driver = Driver::factory()->readyInGombe()->create();
        $this->customer = Customer::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->order = Order::factory()->create([
            'customer_id' => $this->customer->id,
            'status' => OrderStatus::PickedUp,
            'address_snapshot' => ['address' => '12 avenue du Port', 'lat' => self::DOOR[0], 'lng' => self::DOOR[1]],
        ]);
        $this->order->branch->restaurant->forceFill(['name' => 'Burger Lab'])->save();
    }

    private function delivery(DeliveryStage $stage = DeliveryStage::ToCustomer): Delivery
    {
        return Delivery::factory()->forOrder($this->order)->carriedBy($this->driver, $stage)->create();
    }

    /** The driver's phone reports a position, two minutes after the last. */
    private function at(float $lat, float $lng): void
    {
        $this->travel(2)->minutes();

        $this->actingAs($this->driver->user)
            ->postJson('/api/v1/driver/location', ['lat' => $lat, 'lng' => $lng, 'accuracy_m' => 10])
            ->assertOk()
            ->assertJsonPath('data.accepted', true);
    }

    /** @return list<SendPushNotification> */
    private function nearbyPushes(): array
    {
        return Queue::pushed(SendPushNotification::class)
            ->filter(fn (SendPushNotification $job): bool => ($job->data['type'] ?? null) === 'order.driver_nearby')
            ->values()->all();
    }

    #[Test]
    public function the_customer_is_told_once_when_the_driver_gets_close(): void
    {
        $delivery = $this->delivery();

        // About 1.8 km away: nothing yet.
        $this->at(-4.3167, 15.3000);
        $this->assertSame([], $this->nearbyPushes());
        $this->assertNull($delivery->fresh()->driver_nearby_at);

        // About 250 m away.
        $this->at(-4.3280, 15.3090);
        $pushes = $this->nearbyPushes();
        $this->assertCount(1, $pushes);
        $this->assertSame((int) $this->customer->user_id, $pushes[0]->userId);
        $this->assertSame('customer', $pushes[0]->app);
        $this->assertSame('Your driver is close', $pushes[0]->title);
        $this->assertSame('Order :reference is nearly there. Have your code ready.', $pushes[0]->body);
        // A tap opens the order's tracking.
        $this->assertSame($this->order->public_id, $pushes[0]->data['order_id']);
        $this->assertSame($this->order->reference, $pushes[0]->replace['reference']);
        $this->assertNotNull($delivery->fresh()->driver_nearby_at);
        $this->assertSame('Votre livreur est tout près', __($pushes[0]->title, [], 'fr'));

        // Closer still, and at the door: not again.
        $this->at(-4.3295, 15.3098);
        $this->at(self::DOOR[0], self::DOOR[1]);
        $this->assertCount(1, $this->nearbyPushes());
    }

    #[Test]
    public function not_before_the_driver_has_the_food(): void
    {
        // Passing near the customer on the way to the restaurant.
        $delivery = $this->delivery(DeliveryStage::ToRestaurant);
        $this->order->forceFill(['status' => OrderStatus::Dispatched])->save();

        $this->at(-4.3280, 15.3090);

        $this->assertSame([], $this->nearbyPushes());
        $this->assertNull($delivery->fresh()->driver_nearby_at);
    }

    #[Test]
    public function a_customer_who_turned_order_updates_off_finds_it_in_the_inbox_only(): void
    {
        $this->customer->forceFill(['notify_order_updates' => false])->save();
        $delivery = $this->delivery();

        $this->at(-4.3280, 15.3090);

        $this->assertSame([], $this->nearbyPushes());
        $this->assertNotNull($delivery->fresh()->driver_nearby_at);
        $this->assertSame(1, DB::table('user_notifications')
            ->where('user_id', $this->customer->user_id)
            ->where('type', 'order.driver_nearby')
            ->count());
    }

    #[Test]
    public function a_refused_fix_tells_nobody(): void
    {
        $delivery = $this->delivery();

        // Made up by a mock-location app, right at the door.
        $this->travel(2)->minutes();
        $this->actingAs($this->driver->user)
            ->postJson('/api/v1/driver/location', ['lat' => self::DOOR[0], 'lng' => self::DOOR[1], 'is_mocked' => true])
            ->assertOk()
            ->assertJsonPath('data.accepted', false);

        $this->assertSame([], $this->nearbyPushes());
        $this->assertNull($delivery->fresh()->driver_nearby_at);
    }
}
