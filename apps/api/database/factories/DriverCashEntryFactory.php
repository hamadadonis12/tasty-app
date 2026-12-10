<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Driver;
use App\Models\DriverCashEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for DriverCashEntry (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DriverCashEntry>
 */
class DriverCashEntryFactory extends Factory
{
    protected $model = DriverCashEntry::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'driver_id' => Driver::factory(),
            'kind' => 'collected',
            'amount_minor' => 1,
            'currency' => 'CDF',
            'occurred_at' => now(),
        ];
    }
}
