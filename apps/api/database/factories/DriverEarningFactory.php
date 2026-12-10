<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DriverEarning (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DriverEarning>
 */
class DriverEarningFactory extends Factory
{
    protected $model = DriverEarning::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'driver_id' => Driver::factory(),
            'delivery_id' => Delivery::factory(),
            'amount_centimes' => 1,
            'earned_at' => now(),
        ];
    }
}
