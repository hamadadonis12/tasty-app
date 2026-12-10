<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\City;
use App\Models\Restaurant;
use App\Models\SettlementStatement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SettlementStatement (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SettlementStatement>
 */
class SettlementStatementFactory extends Factory
{
    protected $model = SettlementStatement::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'number' => Str::lower(Str::random(24)),
            'party_type' => 'restaurant',
            'restaurant_id' => Restaurant::factory(),
            'city_id' => City::factory(),
            'currency' => 'CDF',
            'period_start' => now(),
            'period_end' => now(),
        ];
    }
}
