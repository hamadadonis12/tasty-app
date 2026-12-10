<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CommissionRule;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for CommissionRule (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<CommissionRule>
 */
class CommissionRuleFactory extends Factory
{
    protected $model = CommissionRule::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'restaurant_id' => Restaurant::factory(),
            'currency' => 'CDF',
            'effective_from' => now(),
        ];
    }
}
