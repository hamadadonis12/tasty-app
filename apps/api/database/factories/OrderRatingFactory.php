<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OrderRating (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OrderRating>
 */
class OrderRatingFactory extends Factory
{
    protected $model = OrderRating::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'customer_id' => Customer::factory(),
            'restaurant_id' => Restaurant::factory(),
            'branch_id' => Branch::factory(),
            'restaurant_score' => 1,
        ];
    }
}
