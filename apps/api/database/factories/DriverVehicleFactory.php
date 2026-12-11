<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Drivers\VehicleType;
use App\Models\Driver;
use App\Models\DriverVehicle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DriverVehicle (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DriverVehicle>
 */
class DriverVehicleFactory extends Factory
{
    protected $model = DriverVehicle::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'driver_id' => Driver::factory(),
            'type' => VehicleType::cases()[0],
        ];
    }
}
