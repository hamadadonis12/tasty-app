<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\City;
use App\Models\SupportCase;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SupportCase (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SupportCase>
 */
class SupportCaseFactory extends Factory
{
    protected $model = SupportCase::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'reference' => Str::lower(Str::random(16)),
            'source' => fake()->word(),
            'topic_code' => fake()->word(),
            'priority' => 'urgent',
            'city_id' => City::factory(),
            'opened_at' => now(),
            'respond_by' => now(),
            'resolve_by' => now(),
        ];
    }
}
