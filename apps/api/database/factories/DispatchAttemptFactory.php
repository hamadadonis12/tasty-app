<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\DispatchAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DispatchAttempt (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DispatchAttempt>
 */
class DispatchAttemptFactory extends Factory
{
    protected $model = DispatchAttempt::class;

    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'ring_reached' => 1,
            'candidates_found' => 1,
            'outcome' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
