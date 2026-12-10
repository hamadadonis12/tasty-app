<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\BusyFeeRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for BusyFeeRule (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<BusyFeeRule>
 */
class BusyFeeRuleFactory extends Factory
{
    protected $model = BusyFeeRule::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->words(2, true),
            'surcharge_type' => 'fixed',
            'surcharge_value' => 1,
            // A rule needs a trigger: a share of drivers busy, or set hours.
            'demand_ratio_basis_points' => 15000,
        ];
    }
}
