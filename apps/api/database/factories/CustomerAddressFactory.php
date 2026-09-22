<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CustomerAddress> */
class CustomerAddressFactory extends Factory
{
    protected $model = CustomerAddress::class;

    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'label' => 'Home',
            'address' => fake()->streetAddress().', Kinshasa',
            // Kintambo, a little west of the Gombe branch.
            'lat' => -4.3300,
            'lng' => 15.2900,
        ];
    }

    public function at(float $lat, float $lng): static
    {
        return $this->state(fn (): array => ['lat' => $lat, 'lng' => $lng]);
    }
}
