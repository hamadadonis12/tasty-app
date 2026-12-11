<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for DiscountRedemption (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<DiscountRedemption>
 */
class DiscountRedemptionFactory extends Factory
{
    protected $model = DiscountRedemption::class;

    public function definition(): array
    {
        return [
            'discount_code_id' => DiscountCode::factory(),
            'customer_id' => Customer::factory(),
            'order_id' => Order::factory(),
            'amount_minor' => 1,
            'currency' => 'CDF',
        ];
    }
}
