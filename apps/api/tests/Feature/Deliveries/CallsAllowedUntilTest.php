<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `calls_allowed_until` on the customer's order and tracking
 * (docs/ops/in-app-calls.md): the app shows its call-back row while that
 * time is ahead, so it must say exactly what the call endpoint does.
 */
final class CallsAllowedUntilTest extends TestCase
{
    use RefreshDatabase;

    private User $customerUser;

    private Customer $customer;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        // Each case starts a call: the per-minute limit on starting calls is
        // not what is being tested here.
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', 'UTC'));

        $this->customerUser = User::factory()->create();
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id]);
        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $delivery */
    private function order(string $status, ?array $delivery): Order
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'status' => $status]);

        if ($delivery !== null) {
            Delivery::factory()->forOrder($order)->create($delivery + ['driver_id' => $this->driver->id, 'assigned_at' => now()->subMinutes(20)]);
        }

        return $order;
    }

    /**
     * What the order, the tracking and the call endpoint say. A call that
     * gets through is hung up straight away, so the next case is not busy.
     *
     * @return array{order: string|null, tracking: string|null, call_allowed: bool, refusal: string|null}
     */
    private function ask(Order $order): array
    {
        $this->actingAs($this->customerUser);
        $fromOrder = $this->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()->json('data.calls_allowed_until');
        $fromTracking = $this->getJson("/api/v1/customer/orders/{$order->public_id}/tracking")->assertOk()->json('data.calls_allowed_until');

        $call = $this->postJson("/api/v1/customer/orders/{$order->public_id}/calls");
        if ($call->status() === 201) {
            $this->postJson('/api/v1/calls/'.$call->json('data.id').'/end')->assertOk();
        }

        return [
            'order' => $fromOrder,
            'tracking' => $fromTracking,
            'call_allowed' => $call->status() === 201,
            'refusal' => $call->json('error.details.reason') ?? $call->json('error.code'),
        ];
    }

    private function assertAgree(Order $order, ?string $expected, string $case): void
    {
        $answer = $this->ask($order);

        $this->assertSame($expected, $answer['order'], "{$case}: the order");
        $this->assertSame($answer['order'], $answer['tracking'], "{$case}: the order and the tracking disagree");

        $ahead = $answer['order'] !== null && CarbonImmutable::parse($answer['order'])->greaterThanOrEqualTo(now());
        $this->assertSame($ahead, $answer['call_allowed'], "{$case}: calls_allowed_until and the call endpoint disagree ({$answer['refusal']})");
    }

    #[Test]
    public function the_order_the_tracking_and_the_call_endpoint_agree_at_every_stage(): void
    {
        // No delivery yet, and an offer no driver has taken: nobody to call.
        $this->assertAgree($this->order('placed', null), null, 'no delivery');
        $this->assertAgree($this->order('ready', ['stage' => DeliveryStage::OfferPending, 'driver_id' => null]), null, 'no driver');

        // Under way: open, at least until half an hour from now.
        $this->assertAgree(
            $this->order('picked_up', ['stage' => DeliveryStage::ToCustomer]),
            now()->addMinutes(30)->toIso8601String(),
            'under way',
        );

        // Delivered or cancelled: half an hour from the end.
        $this->assertAgree(
            $this->order('delivered', ['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(10)]),
            now()->addMinutes(20)->toIso8601String(),
            'delivered 10 minutes ago',
        );
        $this->assertAgree(
            $this->order('delivered', ['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(30)]),
            now()->toIso8601String(),
            'delivered exactly 30 minutes ago',
        );
        $this->assertAgree(
            $this->order('delivered', ['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(45)]),
            now()->subMinutes(15)->toIso8601String(),
            'delivered 45 minutes ago',
        );
        $this->assertAgree(
            $this->order('cancelled', ['stage' => DeliveryStage::Cancelled, 'cancelled_at' => now()->subMinutes(5)]),
            now()->addMinutes(25)->toIso8601String(),
            'cancelled 5 minutes ago',
        );

        // Taken from its driver: that driver is no longer part of the order.
        $this->assertAgree($this->order('ready', ['stage' => DeliveryStage::Reassigned]), null, 'reassigned');
    }

    #[Test]
    public function the_latest_delivery_with_a_driver_decides_as_it_does_for_the_call(): void
    {
        // Reassigned, then carried and delivered by a second driver.
        $order = $this->order('delivered', ['stage' => DeliveryStage::Reassigned]);
        Delivery::factory()->forOrder($order)->create([
            'driver_id' => Driver::factory()->readyInGombe()->create()->id,
            'stage' => DeliveryStage::Delivered,
            'assigned_at' => now()->subMinutes(15),
            'delivered_at' => now()->subMinutes(5),
        ]);

        $this->assertAgree($order, now()->addMinutes(25)->toIso8601String(), 'second driver');
    }

    #[Test]
    public function with_calls_switched_off_there_is_no_time_and_no_call(): void
    {
        config(['features.flags.in-app-calls.rollout_percent' => 0]);

        $this->assertAgree($this->order('picked_up', ['stage' => DeliveryStage::ToCustomer]), null, 'switched off');
    }

    #[Test]
    public function the_window_follows_the_setting(): void
    {
        config(['calls.window_minutes_after' => 10]);
        $order = $this->order('delivered', ['stage' => DeliveryStage::Delivered, 'delivered_at' => now()->subMinutes(5)]);

        $this->assertAgree($order, now()->addMinutes(5)->toIso8601String(), 'ten-minute window');

        $this->travel(6)->minutes();
        $this->assertAgree($order, now()->subMinute()->toIso8601String(), 'ten-minute window, later');
    }
}
