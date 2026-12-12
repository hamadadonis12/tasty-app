<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Restaurant;
use App\Models\RestaurantContract;
use App\Models\RestaurantContractAcceptance;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for a restaurant accepting a contract version (close-out A5).
 *
 * @extends Factory<RestaurantContractAcceptance>
 */
class RestaurantContractAcceptanceFactory extends Factory
{
    protected $model = RestaurantContractAcceptance::class;

    public function definition(): array
    {
        return [
            'restaurant_id' => Restaurant::factory(),
            'restaurant_contract_id' => RestaurantContract::factory()->published(),
            'accepted_by_user_id' => User::factory(),
            'accepted_at' => now(),
            'ip_address' => '127.0.0.1',
        ];
    }
}
