<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for SettlementLine (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<SettlementLine>
 */
class SettlementLineFactory extends Factory
{
    protected $model = SettlementLine::class;

    public function definition(): array
    {
        return [
            'settlement_statement_id' => SettlementStatement::factory(),
            'kind' => 'order',
            'reference' => fake()->word(),
            'occurred_at' => now(),
        ];
    }
}
