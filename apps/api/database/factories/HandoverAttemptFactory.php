<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Delivery;
use App\Models\HandoverAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for HandoverAttempt (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<HandoverAttempt>
 */
class HandoverAttemptFactory extends Factory
{
    protected $model = HandoverAttempt::class;

    public function definition(): array
    {
        return [
            'delivery_id' => Delivery::factory(),
            'result' => fake()->word(),
            'attempted_at' => now(),
        ];
    }
}
