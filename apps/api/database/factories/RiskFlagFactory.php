<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RiskFlag;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for RiskFlag (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<RiskFlag>
 */
class RiskFlagFactory extends Factory
{
    protected $model = RiskFlag::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'rule' => fake()->word(),
            'subject_type' => fake()->word(),
            'subject_key' => fake()->word(),
        ];
    }
}
