<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $customer = Customer::factory();

        return [
            'branch_id' => Branch::factory(),
            'customer_id' => $customer,
            'customer_address_id' => CustomerAddress::factory(),
            'status' => OrderStatus::Placed,
            'subtotal_centimes' => 850000,
            'delivery_fee_centimes' => 250000,
            'total_centimes' => 1100000,
            'allowed_vehicle_types' => ['moto', 'car'],
            'placed_at' => now(),
        ];
    }

    public function status(OrderStatus $status): static
    {
        return $this->state(fn (): array => ['status' => $status]);
    }

    public function ready(): static
    {
        return $this->state(fn (): array => [
            'status' => OrderStatus::Ready,
            'accepted_at' => now()->subMinutes(20),
            'ready_at' => now(),
        ]);
    }
}
