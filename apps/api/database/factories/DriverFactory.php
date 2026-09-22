<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Drivers\KycStatus;
use App\Domain\Drivers\VehicleType;
use App\Domain\Providers\H3Index;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Models\DriverVehicle;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Driver> */
class DriverFactory extends Factory
{
    protected $model = Driver::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->driver(),
            'managed_by' => 'tastylife',
            'kyc_status' => KycStatus::Pending,
            'availability' => 'offline',
            'idle_since' => null,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'kyc_status' => KycStatus::Approved,
            'kyc_decided_at' => now(),
        ]);
    }

    public function online(): static
    {
        return $this->state(fn (): array => [
            'availability' => 'online',
            'last_online_at' => now(),
            'idle_since' => now()->subMinutes(5),
        ]);
    }

    public function offline(): static
    {
        return $this->state(fn (): array => ['availability' => 'offline']);
    }

    public function suspendedKyc(): static
    {
        return $this->state(fn (): array => ['kyc_status' => KycStatus::Suspended]);
    }

    public function idleFor(int $minutes): static
    {
        return $this->state(fn (): array => ['idle_since' => now()->subMinutes($minutes)]);
    }

    public function withVehicle(VehicleType $type = VehicleType::Moto): static
    {
        return $this->afterCreating(fn (Driver $driver) => DriverVehicle::create([
            'driver_id' => $driver->id,
            'type' => $type,
            'plate' => 'KN '.fake()->numerify('####'),
            'active' => true,
        ]));
    }

    /**
     * Places the driver at a coordinate with a fresh fix.
     *
     * $secondsAgo exists so a test can put a driver just inside or just
     * outside the freshness TTL without sleeping.
     */
    public function at(float $lat, float $lng, int $secondsAgo = 5): static
    {
        return $this->afterCreating(function (Driver $driver) use ($lat, $lng, $secondsAgo): void {
            $location = DriverLocation::create([
                'driver_id' => $driver->id,
                'lat' => $lat,
                'lng' => $lng,
                'h3_cell' => app(H3Index::class)
                    ->latLngToCell($lat, $lng, (int) config('dispatch.h3.resolution')),
                'accuracy_m' => 8,
                'recorded_at' => now()->subSeconds($secondsAgo),
            ]);

            $driver->forceFill(['current_location_id' => $location->id])->save();
        });
    }

    /** Ready to work: approved, online, with a moto, sitting in Gombe. */
    public function readyInGombe(int $secondsAgo = 5): static
    {
        return $this->approved()->online()->withVehicle()->at(-4.3167, 15.3000, $secondsAgo);
    }
}
