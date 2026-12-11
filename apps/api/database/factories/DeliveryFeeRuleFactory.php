<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryFeeRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DeliveryFeeRule (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DeliveryFeeRule>
 */
class DeliveryFeeRuleFactory extends Factory
{
    protected $model = DeliveryFeeRule::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->words(2, true),
        ];
    }
}
