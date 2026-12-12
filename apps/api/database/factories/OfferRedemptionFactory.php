<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Offer;
use App\Models\OfferRedemption;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for OfferRedemption: one order's use of an offer.
 *
 * @extends Factory<OfferRedemption>
 */
class OfferRedemptionFactory extends Factory
{
    protected $model = OfferRedemption::class;

    public function definition(): array
    {
        return [
            'offer_id' => Offer::factory(),
            'order_id' => fn () => Order::factory()->create()->getKey(),
            'customer_id' => fn () => Customer::factory()->create()->getKey(),
            'amount_minor' => 100000,
            'currency' => 'CDF',
            'status' => 'applied',
        ];
    }
}
