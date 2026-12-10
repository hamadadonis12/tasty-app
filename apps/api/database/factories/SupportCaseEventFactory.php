<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for SupportCaseEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SupportCaseEvent>
 */
class SupportCaseEventFactory extends Factory
{
    protected $model = SupportCaseEvent::class;

    public function definition(): array
    {
        return [
            'support_case_id' => SupportCase::factory(),
            'action' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
