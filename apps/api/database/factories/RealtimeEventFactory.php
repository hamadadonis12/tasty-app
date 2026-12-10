<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RealtimeEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for RealtimeEvent (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<RealtimeEvent>
 */
class RealtimeEventFactory extends Factory
{
    protected $model = RealtimeEvent::class;

    public function definition(): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'type' => fake()->word(),
            'audience_type' => fake()->word(),
            'audience_id' => 1,
            'payload' => [],
            'created_at' => now(),
        ];
    }
}
