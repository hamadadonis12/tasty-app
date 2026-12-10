<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DriverLocation (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DriverLocation>
 */
class DriverLocationFactory extends Factory
{
    protected $model = DriverLocation::class;

    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'lat' => 0,
            'lng' => 0,
            'h3_cell' => '88838e32c9fffff',
            'recorded_at' => now(),
        ];
    }
}
