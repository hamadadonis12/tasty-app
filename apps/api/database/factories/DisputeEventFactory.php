<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Dispute;
use App\Models\DisputeEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DisputeEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DisputeEvent>
 */
class DisputeEventFactory extends Factory
{
    protected $model = DisputeEvent::class;

    public function definition(): array
    {
        return [
            'dispute_id' => Dispute::factory(),
            'action' => fake()->word(),
            'actor_party' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
