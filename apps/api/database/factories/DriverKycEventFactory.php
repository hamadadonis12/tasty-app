<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverKycEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DriverKycEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DriverKycEvent>
 */
class DriverKycEventFactory extends Factory
{
    protected $model = DriverKycEvent::class;

    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'to_status' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
