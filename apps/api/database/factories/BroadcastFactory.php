<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Broadcast;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for Broadcast (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<Broadcast>
 */
class BroadcastFactory extends Factory
{
    protected $model = Broadcast::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'audience' => 'customers',
            'kind' => 'offers',
            'title_en' => fake()->word(),
            'body_en' => fake()->word(),
            'title_fr' => fake()->word(),
            'body_fr' => fake()->word(),
        ];
    }
}
