<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ReconciliationMismatch;
use App\Models\ReconciliationReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for ReconciliationMismatch (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<ReconciliationMismatch>
 */
class ReconciliationMismatchFactory extends Factory
{
    protected $model = ReconciliationMismatch::class;

    public function definition(): array
    {
        return [
            'reconciliation_report_id' => ReconciliationReport::factory(),
            'code' => fake()->word(),
            'currency' => 'CDF',
        ];
    }
}
