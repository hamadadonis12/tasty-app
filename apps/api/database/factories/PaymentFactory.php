<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for Payment (tracker G-177): a valid row with only the required
 * columns filled; tests set what they care about.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            // The order's own customer.
            'customer_id' => fn (array $attributes): int => (int) Order::query()->whereKey($attributes['order_id'])->value('customer_id'),
            'provider' => 'sandbox',
            'method' => PaymentMethod::cases()[0],
            'payer_last4' => fake()->numerify('####'),
            'amount_centimes' => 1,
            'currency' => 'CDF',
            'status' => PaymentStatus::cases()[0],
        ];
    }
}
