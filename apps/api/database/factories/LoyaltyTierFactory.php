<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\LoyaltyTier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for LoyaltyTier (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<LoyaltyTier>
 */
class LoyaltyTierFactory extends Factory
{
    protected $model = LoyaltyTier::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'code' => Str::lower(Str::random(24)),
            'name_en' => fake()->word(),
            'name_fr' => fake()->word(),
            'min_points' => 1,
        ];
    }
}
