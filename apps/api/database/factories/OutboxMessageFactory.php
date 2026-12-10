<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OutboxMessage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OutboxMessage (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OutboxMessage>
 */
class OutboxMessageFactory extends Factory
{
    protected $model = OutboxMessage::class;

    public function definition(): array
    {
        return [
            'event_id' => (string) Str::uuid(),
            'topic' => fake()->word(),
            'type' => fake()->word(),
            'partition_key' => fake()->word(),
            'payload' => [],
            'available_at' => now(),
        ];
    }
}
