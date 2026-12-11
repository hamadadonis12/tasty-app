<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\City;
use App\Models\ReconciliationReport;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for ReconciliationReport (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<ReconciliationReport>
 */
class ReconciliationReportFactory extends Factory
{
    protected $model = ReconciliationReport::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'business_date' => now()->toDateString(),
            'city_id' => City::factory(),
            'totals' => [],
            'generated_at' => now(),
        ];
    }
}
