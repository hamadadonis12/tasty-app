<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for OrderItemModifier (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<OrderItemModifier>
 */
class OrderItemModifierFactory extends Factory
{
    protected $model = OrderItemModifier::class;

    public function definition(): array
    {
        return [
            'order_item_id' => OrderItem::factory(),
            'name' => fake()->words(2, true),
            'price_delta_centimes' => 1,
        ];
    }
}
