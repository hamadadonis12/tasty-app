<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DispatchAttempt;
use App\Models\DispatchAttemptRejection;
use App\Models\Driver;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DispatchAttemptRejection (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DispatchAttemptRejection>
 */
class DispatchAttemptRejectionFactory extends Factory
{
    protected $model = DispatchAttemptRejection::class;

    public function definition(): array
    {
        return [
            'dispatch_attempt_id' => DispatchAttempt::factory(),
            'driver_id' => Driver::factory(),
            'reason' => fake()->word(),
        ];
    }
}
