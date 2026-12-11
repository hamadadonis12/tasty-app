<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Deliveries\DeliveryStage;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a delivery (tracker G-177): waiting for a driver, with the
 * pickup and drop-off cells of its own order, and a 2,500 franc payout.
 *
 * @extends Factory<Delivery>
 */
class DeliveryFactory extends Factory
{
    protected $model = Delivery::class;

    /** Used when the order has no branch or address cell yet. */
    private const GOMBE = '88838e32c9fffff';

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'order_id' => Order::factory(),
            'stage' => DeliveryStage::OfferPending,
            'branch_h3' => fn (array $attributes): string => self::order($attributes)?->branch->h3_cell ?? self::GOMBE,
            'customer_h3' => fn (array $attributes): string => self::order($attributes)?->address->h3_cell ?? self::GOMBE,
            'payout_centimes' => 250000,
        ];
    }

    /** The delivery of this order. */
    public function forOrder(Order $order): static
    {
        return $this->state(fn (): array => ['order_id' => $order->id]);
    }

    /** Carried by this driver, at this stage (on the way to the restaurant unless said). */
    public function carriedBy(Driver $driver, DeliveryStage $stage = DeliveryStage::ToRestaurant): static
    {
        return $this->state(fn (): array => ['driver_id' => $driver->id, 'stage' => $stage]);
    }

    /** @param  array<string, mixed>  $attributes */
    private static function order(array $attributes): ?Order
    {
        return Order::query()->with(['branch', 'address'])->find($attributes['order_id'] ?? null);
    }
}
