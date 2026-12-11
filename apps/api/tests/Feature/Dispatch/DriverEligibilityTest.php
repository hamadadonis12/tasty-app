<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\DriverEligibility;
use App\Domain\Drivers\VehicleType;
use App\Models\Branch;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The nine eligibility filters, each proved to exclude on its own.
 *
 * Every test starts from a driver who would be dispatched, changes exactly one
 * thing, and asserts both that they are now excluded and which rule did it.
 * Asserting the reason matters: it is written to dispatch_attempt_rejections,
 * and it is the only thing that lets an operator answer "why did nobody get
 * this order" with something better than a shrug.
 */
final class DriverEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private DriverEligibility $eligibility;

    private Branch $branch;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->eligibility = app(DriverEligibility::class);
        $this->branch = Branch::factory()->create();
        $this->order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
    }

    private function readyDriver(int $locationAgeSeconds = 5): Driver
    {
        return Driver::factory()->readyInGombe($locationAgeSeconds)->create()->fresh();
    }

    #[Test]
    public function a_fully_ready_driver_is_eligible(): void
    {
        $this->assertNull($this->eligibility->reject($this->readyDriver(), $this->order, $this->branch));
    }

    #[Test]
    public function a_driver_who_is_not_tasty_managed_is_excluded(): void
    {
        $driver = $this->readyDriver();
        $driver->forceFill(['managed_by' => 'partner_fleet'])->save();

        // v1 is Tasty-managed drivers only, and that is a dispatch rule rather
        // than an assumption baked into the absence of other kinds.
        $this->assertSame(
            DriverEligibility::MANAGED,
            $this->eligibility->reject($driver->fresh(), $this->order, $this->branch)
        );
    }

    #[Test]
    public function a_suspended_account_is_excluded_even_though_middleware_never_ran(): void
    {
        $driver = $this->readyDriver();
        $driver->user->suspend('Under investigation');

        // Dispatch runs on a queue worker, where there is no request and so no
        // middleware to have rejected them earlier.
        $this->assertSame(
            DriverEligibility::SUSPENDED,
            $this->eligibility->reject($driver->fresh(), $this->order, $this->branch)
        );
    }

    #[Test]
    public function an_unapproved_driver_is_excluded(): void
    {
        foreach (['pending', 'rejected', 'suspended'] as $status) {
            $driver = $this->readyDriver();
            $driver->forceFill(['kyc_status' => $status])->save();

            $this->assertSame(
                DriverEligibility::KYC,
                $this->eligibility->reject($driver->fresh(), $this->order, $this->branch),
                "KYC status {$status} should exclude the driver"
            );
        }
    }

    #[Test]
    public function an_offline_driver_is_excluded(): void
    {
        $driver = $this->readyDriver();
        $driver->forceFill(['availability' => 'offline'])->save();

        $this->assertSame(
            DriverEligibility::OFFLINE,
            $this->eligibility->reject($driver->fresh(), $this->order, $this->branch)
        );
    }

    #[Test]
    public function a_stale_location_excludes_the_driver_at_the_ttl_boundary(): void
    {
        $ttl = (int) config('dispatch.location_ttl_seconds');
        // The clock stands still, so a slow machine cannot push the "one
        // second inside" driver over the line between setup and the check.
        $this->freezeTime();

        // One second inside the window: still dispatchable.
        $fresh = $this->readyDriver($ttl - 1);
        $this->assertNull($this->eligibility->reject($fresh, $this->order, $this->branch));

        // One second past it: the fix is no longer trustworthy. A driver in a
        // tunnel or one who force-quit the app still has a position; it is
        // just no longer true, and dispatching on it strands the order.
        $stale = $this->readyDriver($ttl + 1);
        $this->assertSame(
            DriverEligibility::STALE_LOCATION,
            $this->eligibility->reject($stale, $this->order, $this->branch)
        );
    }

    #[Test]
    public function a_driver_with_no_location_at_all_is_excluded(): void
    {
        $driver = Driver::factory()->approved()->online()->withVehicle()->create()->fresh();

        $this->assertSame(
            DriverEligibility::STALE_LOCATION,
            $this->eligibility->reject($driver, $this->order, $this->branch)
        );
    }

    #[Test]
    public function a_driver_already_on_a_delivery_is_excluded(): void
    {
        $driver = $this->readyDriver();

        app(DispatchService::class)->dispatch($this->order);
        $delivery = $this->order->fresh()->delivery;
        $delivery->forceFill(['driver_id' => $driver->id, 'stage' => 'toRestaurant'])->save();

        $secondOrder = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        $this->assertSame(
            DriverEligibility::BUSY,
            $this->eligibility->reject($driver->fresh(), $secondOrder, $this->branch)
        );
    }

    #[Test]
    public function a_driver_with_no_active_vehicle_is_excluded(): void
    {
        $driver = $this->readyDriver();
        $driver->vehicles()->update(['active' => false]);

        $this->assertSame(
            DriverEligibility::NO_VEHICLE,
            $this->eligibility->reject($driver->fresh(), $this->order, $this->branch)
        );
    }

    #[Test]
    public function a_vehicle_the_order_does_not_allow_excludes_the_driver(): void
    {
        $bicycle = Driver::factory()
            ->approved()->online()
            ->withVehicle(VehicleType::Bicycle)
            ->at(-4.3167, 15.3000)
            ->create()->fresh();

        // A three-crate catering run is not a bicycle job.
        $carOnly = Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'allowed_vehicle_types' => ['car'],
        ]);

        $this->assertSame(
            DriverEligibility::VEHICLE,
            $this->eligibility->reject($bicycle, $carOnly, $this->branch)
        );

        // And an order that names no restriction takes anyone.
        $unrestricted = Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'allowed_vehicle_types' => [],
        ]);

        $this->assertNull($this->eligibility->reject($bicycle, $unrestricted, $this->branch));
    }

    #[Test]
    public function a_driver_outside_the_branch_operational_zone_is_excluded(): void
    {
        $zone = DeliveryZone::create(['name' => 'Gombe core', 'active' => true]);
        $this->branch->forceFill(['delivery_zone_id' => $zone->id])->save();

        $driver = $this->readyDriver();

        // The zone exists but does not contain the driver's cell.
        DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => '88838ea8e7fffff']);

        $this->assertSame(
            DriverEligibility::ZONE,
            $this->eligibility->reject($driver, $this->order, $this->branch->fresh())
        );

        // Add the driver's own cell and they qualify.
        DeliveryZoneCell::create([
            'delivery_zone_id' => $zone->id,
            'h3_cell' => $driver->currentLocation->h3_cell,
        ]);

        $this->assertNull($this->eligibility->reject($driver, $this->order, $this->branch->fresh()));
    }

    #[Test]
    public function a_branch_with_no_zone_does_not_restrict_anyone(): void
    {
        $this->assertNull($this->branch->delivery_zone_id);
        $this->assertNull($this->eligibility->reject($this->readyDriver(), $this->order, $this->branch));
    }
}
