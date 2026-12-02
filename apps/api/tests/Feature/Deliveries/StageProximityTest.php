<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A driver has to be near the place a step is about (audit G-150).
 *
 * Without it a driver could tap through to "picked up" from anywhere in four
 * taps and receive the customer's name and address.
 */
final class StageProximityTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private Delivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->driver = Driver::factory()->readyInGombe()->create();
        $branch = Branch::factory()->create(['lat' => -4.3167, 'lng' => 15.3000]);
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);

        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);
        $this->delivery = app(DeliveryStateMachine::class)->advance($delivery, DeliveryStage::ToRestaurant, $this->driver);

        // On only now: setting off needs no particular place.
        config(['dispatch.stage_location_check' => true, 'dispatch.stage_check_radius_m' => 750]);
    }

    private function standAt(float $lat, float $lng, ?\DateTimeInterface $at = null): void
    {
        $location = DriverLocation::create([
            'driver_id' => $this->driver->id,
            'lat' => $lat, 'lng' => $lng, 'h3_cell' => '88838e32c9fffff',
            'recorded_at' => $at ?? now(),
        ]);
        $this->driver->forceFill(['current_location_id' => $location->id])->save();
    }

    #[Test]
    public function a_driver_at_the_restaurant_can_say_so(): void
    {
        $this->standAt(-4.3170, 15.3003);

        $moved = app(DeliveryStateMachine::class)->advance($this->delivery, DeliveryStage::AtRestaurant, $this->driver->fresh());

        $this->assertSame(DeliveryStage::AtRestaurant, $moved->stage);
    }

    #[Test]
    public function a_driver_across_town_cannot(): void
    {
        // About 5.5 km away.
        $this->standAt(-4.3667, 15.3000);

        try {
            app(DeliveryStateMachine::class)->advance($this->delivery, DeliveryStage::AtRestaurant, $this->driver->fresh());
            $this->fail('A driver 5 km away was let through.');
        } catch (DomainException $e) {
            $this->assertSame('INVALID_STAGE_TRANSITION', $e->errorCode->value);
            $this->assertGreaterThan(5000, $e->details['distance_m']);
        }

        $this->assertSame(DeliveryStage::ToRestaurant, $this->delivery->fresh()->stage);
    }

    #[Test]
    public function a_driver_whose_position_is_unknown_is_asked_to_turn_location_on(): void
    {
        $this->standAt(-4.3170, 15.3003, now()->subHour());

        try {
            app(DeliveryStateMachine::class)->advance($this->delivery, DeliveryStage::AtRestaurant, $this->driver->fresh());
            $this->fail('A stale position was trusted.');
        } catch (DomainException $e) {
            $this->assertSame('LOCATION_STALE', $e->errorCode->value);
        }
    }
}
