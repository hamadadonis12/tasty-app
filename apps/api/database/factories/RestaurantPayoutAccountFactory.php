<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\RestaurantPayoutAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a restaurant payout account (close-out A5): an Orange Money
 * number waiting for review; verified() makes it the one in use.
 *
 * @extends Factory<RestaurantPayoutAccount>
 */
class RestaurantPayoutAccountFactory extends Factory
{
    protected $model = RestaurantPayoutAccount::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'restaurant_id' => Restaurant::factory(),
            'method' => 'mobile_money',
            'network' => 'orange_money',
            'details' => ['phone' => '+243899000452', 'holder_name' => 'Chez Maman SARL'],
            'label' => 'Orange Money ••• 0452',
            'status' => 'pending',
            'submitted_at' => now(),
            'usable_from' => now()->addHours(24),
        ];
    }

    public function verified(): static
    {
        return $this->state(fn (): array => [
            'status' => 'verified',
            'submitted_at' => now()->subDays(2),
            'verified_at' => now()->subDay(),
            'usable_from' => now()->subDay(),
        ]);
    }
}
