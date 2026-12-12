<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Notifications\LiveActivities;
use App\Application\Orders\KitchenEstimate;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Jobs\SendLiveActivityUpdate;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\LiveActivityToken;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Prep time from the POS or the kitchen (close-out): "accept, ready in 25
 * minutes" gives the customer an arrival window and moves the iPhone's Live
 * Activity, until a driver is found and the delivery's own estimate takes
 * over.
 */
final class KitchenEstimateTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Branch $branch;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'preparation_minutes' => 20]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }
        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);

        $user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $user->id]);
        $this->order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Placed,
            'fulfilment' => 'delivery',
        ]);
        // The customer has the order on their lock screen.
        LiveActivityToken::create(['order_id' => $this->order->id, 'user_id' => $user->id, 'install_id' => 'i-1', 'token' => str_repeat('a', 64), 'locale' => 'en']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function accept(array $extra = [])
    {
        return $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$this->order->public_id}/stage", ['to_status' => 'accepted'] + $extra);
    }

    #[Test]
    public function accepting_with_a_prep_time_gives_the_customer_an_arrival_window(): void
    {
        $this->accept(['preparation_minutes' => 25])->assertOk();

        $order = $this->order->fresh();
        $this->assertSame(25, $order->preparation_minutes);
        $this->assertTrue($order->estimated_ready_at->equalTo(now()->addMinutes(25)));
        // Ready time plus the trip and the time to find a driver.
        $this->assertTrue($order->estimated_arrival_at->greaterThanOrEqualTo(now()->addMinutes(25 + (int) config('orders.scheduling.dispatch_buffer_minutes', 10))));

        $arrival = CustomerOrderResource::arrival($order);
        $this->assertNotNull($arrival);
        $this->assertSame($order->estimated_arrival_at->toIso8601String(), $arrival['eta_at']);
        $this->assertSame('on_time', $arrival['status']);

        // The same window on the lock-screen card.
        $state = app(LiveActivities::class)->contentState($order, 'en');
        $this->assertNotNull($state['etaFrom']);
        $this->assertSame((float) Carbon::parse($arrival['to'])->getTimestamp(), $state['etaTo']);
    }

    #[Test]
    public function a_new_prep_time_counts_from_now_and_updates_the_lock_screen_card(): void
    {
        $this->accept(['preparation_minutes' => 25])->assertOk();
        $first = $this->order->fresh()->estimated_arrival_at;

        Queue::fake();
        Carbon::setTestNow(now()->addMinutes(20));
        // "10 more minutes", without the order changing status.
        app(KitchenEstimate::class)->record($this->order->fresh(), 10);

        $order = $this->order->fresh();
        $this->assertTrue($order->estimated_ready_at->equalTo(now()->addMinutes(10)));
        $this->assertTrue($order->estimated_arrival_at->greaterThan($first));
        Queue::assertPushed(SendLiveActivityUpdate::class, fn (SendLiveActivityUpdate $job): bool => $job->orderId === $this->order->id);
    }

    #[Test]
    public function accepting_without_a_prep_time_invents_no_window(): void
    {
        $this->accept()->assertOk();

        $this->assertNull($this->order->fresh()->estimated_arrival_at);
        $this->assertNull(CustomerOrderResource::arrival($this->order->fresh()));
        $this->accept(['preparation_minutes' => 0])->assertUnprocessable();
    }

    #[Test]
    public function once_there_is_a_delivery_its_own_estimate_counts(): void
    {
        $this->accept(['preparation_minutes' => 25])->assertOk();
        $driverEta = now()->addMinutes(50)->startOfMinute();
        Delivery::factory()->create(['order_id' => $this->order->id, 'stage' => DeliveryStage::OfferPending, 'dropoff_eta_at' => $driverEta]);

        $order = $this->order->fresh()->load('delivery');
        $this->assertSame($driverEta->toIso8601String(), CustomerOrderResource::arrival($order)['eta_at']);
        $this->assertTrue(LiveActivities::eta($order)->equalTo($driverEta));
    }

    #[Test]
    public function a_pickup_gets_a_ready_time_but_no_arrival_and_a_finished_order_is_left_alone(): void
    {
        $this->order->forceFill(['fulfilment' => 'pickup'])->save();
        $this->accept(['preparation_minutes' => 15])->assertOk();
        $order = $this->order->fresh();
        $this->assertTrue($order->estimated_ready_at->equalTo(now()->addMinutes(15)));
        $this->assertNull($order->estimated_arrival_at);
        $this->assertNull(CustomerOrderResource::arrival($order));

        $order->forceFill(['status' => OrderStatus::Delivered])->save();
        app(KitchenEstimate::class)->record($order, 40);
        $this->assertSame(15, $order->fresh()->preparation_minutes);
    }
}
