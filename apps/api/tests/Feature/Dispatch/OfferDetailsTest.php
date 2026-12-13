<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Http\Api\V1\Resources\DriverDeliveryResource;
use App\Http\Api\V1\Resources\OfferResource;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the driver is told on an offer, and when the food should arrive
 * (staging report D4, D5, D6, P5).
 */
final class OfferDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create(['preparation_minutes' => 20]);
        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    #[Test]
    public function d4_the_offer_says_the_food_is_ready_instead_of_the_usual_kitchen_time(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $offer = app(DispatchService::class)->dispatch($order)->offers()->sole();

        $pickup = OfferResource::make($offer)['pickup'];

        $this->assertTrue($pickup['food_ready']);
        $this->assertNotNull($pickup['ready_at']);
        // Not "Kitchen needs about 20 min" for food already waiting.
        $this->assertNull($pickup['preparation_minutes']);
    }

    #[Test]
    public function p5_d4_the_arrival_target_is_the_promise_or_a_real_ride_never_now(): void
    {
        // Promised 40 minutes from now when the kitchen accepted it.
        $order = Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'estimated_arrival_at' => now()->addMinutes(40),
        ]);
        $delivery = app(DispatchService::class)->dispatch($order);

        $this->assertEqualsWithDelta(now()->addMinutes(40)->getTimestamp(), $delivery->dropoff_eta_at->getTimestamp(), 2);

        // A promise that can no longer be met: finding a driver and the ride
        // still take time; never "arrive by" the current minute.
        $late = Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'estimated_arrival_at' => now()->subMinutes(5),
        ]);
        $target = DispatchService::arrivalTarget($late, 1.0);
        $buffer = (int) config('orders.scheduling.dispatch_buffer_minutes');
        $this->assertGreaterThanOrEqual(now()->addMinutes($buffer + 1)->getTimestamp() - 1, $target->getTimestamp());
    }

    #[Test]
    public function d5_the_offer_shows_the_tip_beside_the_fee(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id, 'tip_centimes' => 100000, 'tip_source' => 'checkout']);
        $offer = app(DispatchService::class)->dispatch($order)->offers()->sole();

        $data = OfferResource::make($offer);

        $this->assertSame(100000, $data['tip_centimes']);
        $this->assertSame($order->currency ?? 'CDF', $data['tip_currency']);
        $this->assertGreaterThan(0, $data['payout_centimes']);
    }

    #[Test]
    public function d6_the_driver_calls_the_number_the_branch_shows_when_it_has_no_separate_one(): void
    {
        $this->branch->forceFill(['contact_phone' => null, 'public_phone' => '+243 82 000 0001'])->save();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);

        $this->assertSame('+243 82 000 0001', DriverDeliveryResource::make($delivery->fresh())['pickup']['phone']);

        // The branch's own contact number wins when it has one.
        $this->branch->forceFill(['contact_phone' => '+243 81 111 2222'])->save();
        $this->assertSame('+243 81 111 2222', DriverDeliveryResource::make($delivery->fresh())['pickup']['phone']);
    }
}
