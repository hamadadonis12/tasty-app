<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit NF-044: a driver whose app went quiet does not stay "online" forever. */
final class SilentDriversTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function a_driver_silent_for_ten_minutes_is_set_offline_and_a_reporting_one_is_not(): void
    {
        $silent = Driver::factory()->readyInGombe()->create();
        $silent->currentLocation->forceFill(['recorded_at' => now()->subMinutes(30)])->save();
        $silent->forceFill(['last_online_at' => now()->subHour()])->save();

        $reporting = Driver::factory()->readyInGombe()->create();

        Artisan::call('drivers:offline-when-silent');

        $this->assertSame('offline', $silent->fresh()->availability);
        $this->assertNull($silent->fresh()->idle_since);
        $this->assertSame('online', $reporting->fresh()->availability);
    }

    #[Test]
    public function report_r1_a_driver_tied_to_a_stuck_delivery_does_not_stay_online_for_hours(): void
    {
        // Staging: drivers showed "Online" 12 to 14 hours after their last
        // position, because each still held a delivery stuck for days and
        // this job skipped any driver holding a delivery.
        $branch = Branch::factory()->create();
        $stuck = Driver::factory()->readyInGombe()->create();
        $busy = Driver::factory()->readyInGombe()->create();

        foreach ([$stuck, $busy] as $driver) {
            $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
            $delivery = app(DispatchService::class)->dispatch($order);
            app(OfferAcceptance::class)->accept($delivery->offers()->where('driver_id', $driver->id)->sole(), $driver);
        }

        $stuck->currentLocation->forceFill(['recorded_at' => now()->subHours(13)])->save();
        $stuck->forceFill(['last_online_at' => now()->subHours(14)])->save();
        // In a dead spot for twenty minutes: still on the job.
        $busy->currentLocation->forceFill(['recorded_at' => now()->subMinutes(20)])->save();
        $busy->forceFill(['last_online_at' => now()->subHour()])->save();

        Artisan::call('drivers:offline-when-silent');

        $this->assertSame('offline', $stuck->fresh()->availability);
        $this->assertSame('online', $busy->fresh()->availability);
    }
}
