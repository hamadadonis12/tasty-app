<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Models\Driver;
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
}
