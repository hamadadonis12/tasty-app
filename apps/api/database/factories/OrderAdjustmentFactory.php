<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderAdjustment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for OrderAdjustment (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OrderAdjustment>
 */
class OrderAdjustmentFactory extends Factory
{
    protected $model = OrderAdjustment::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'item_name' => fake()->word(),
            'quantity' => 1,
            'reason' => fake()->word(),
            'amount_centimes' => 1,
            'refund_status' => 'none',
        ];
    }
}
