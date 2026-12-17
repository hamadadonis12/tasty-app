<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\FleetCashEntry;
use App\Models\FleetPartner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for FleetCashEntry: a hand-in to TastyLife (the kind that needs
 * no driver).
 *
 * @extends Factory<FleetCashEntry>
 */
class FleetCashEntryFactory extends Factory
{
    protected $model = FleetCashEntry::class;

    public function definition(): array
    {
        return [
            'fleet_partner_id' => fn (): int => (int) FleetPartner::factory()->create()->id,
            'kind' => 'handed_in',
            'amount_minor' => -1,
            'currency' => 'CDF',
            'occurred_at' => now(),
            'created_at' => now(),
        ];
    }
}
