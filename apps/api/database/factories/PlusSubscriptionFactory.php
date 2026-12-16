<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for PlusSubscription (TastyLife Plus): a gift running for the
 * next twenty days; tests set what they care about.
 *
 * @extends Factory<PlusSubscription>
 */
class PlusSubscriptionFactory extends Factory
{
    protected $model = PlusSubscription::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'plus_plan_id' => PlusPlan::factory(),
            'status' => PlusSubscription::ACTIVE,
            'source' => PlusSubscription::GIFT,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(20),
            'currency' => 'CDF',
        ];
    }
}
