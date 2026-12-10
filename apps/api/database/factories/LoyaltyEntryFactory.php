<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for LoyaltyEntry (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<LoyaltyEntry>
 */
class LoyaltyEntryFactory extends Factory
{
    protected $model = LoyaltyEntry::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'customer_id' => Customer::factory(),
            // A goodwill bonus: needs no order.
            'reason' => 'bonus',
            'points' => 100,
            'occurred_at' => now(),
        ];
    }
}
