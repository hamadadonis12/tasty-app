<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\SettlementAdjustment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SettlementAdjustment (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SettlementAdjustment>
 */
class SettlementAdjustmentFactory extends Factory
{
    protected $model = SettlementAdjustment::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'party_type' => 'restaurant',
            'restaurant_id' => Restaurant::factory(),
            'currency' => 'CDF',
            'amount_minor' => 1,
            'reason_code' => fake()->word(),
        ];
    }
}
