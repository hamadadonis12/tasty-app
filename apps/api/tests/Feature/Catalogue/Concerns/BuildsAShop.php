<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue\Concerns;

use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;

/**
 * One restaurant open all week, a dish, a customer with an address near it,
 * and an owner - the fixture the catalogue, money and growth tests share.
 */
trait BuildsAShop
{
    protected const HOME = [-4.3167, 15.3000];

    protected Restaurant $restaurant;

    protected Branch $branch;

    protected MenuCategory $category;

    protected MenuItem $dish;

    protected Customer $customer;

    protected CustomerAddress $address;

    protected User $owner;

    protected function buildShop(string $currency = 'CDF'): void
    {
        // A truncating test earlier in the run may have emptied the lists
        // the migrations seed; put them back (idempotent).
        (new ReferenceDataSeeder)->run();

        $this->restaurant = Restaurant::factory()->create(['name' => 'Burger Lab', 'currency' => $currency]);
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Gombe']);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $this->branch->id]);
        }

        $this->category = MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Burgers']);
        $this->dish = MenuItem::factory()->create([
            'menu_category_id' => $this->category->id,
            'name' => 'Lab Classic',
            'price_centimes' => 850000,
            'position' => 0,
        ]);

        $this->customer = Customer::factory()->create(['phone' => '+243850000001']);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
    }

    protected function customerUser(?Customer $customer = null): User
    {
        $customer ??= $this->customer;
        $user = $customer->user;

        if ($user === null) {
            $user = User::factory()->withRole(Role::Customer)->create();
            $customer->forceFill(['user_id' => $user->id])->save();
        }

        return $user;
    }

    /**
     * An order that has been delivered, with the delivery that carried it.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function deliveredOrder(array $attributes = [], ?Driver $driver = null, ?Customer $customer = null): Order
    {
        $customer ??= $this->customer;

        $order = Order::factory()->create($attributes + [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'customer_address_id' => $this->address->id,
            'status' => OrderStatus::Delivered,
            'currency' => $this->branch->currency,
            'subtotal_centimes' => 1000000,
            'delivery_fee_centimes' => 200000,
            'total_centimes' => 1200000,
            'placed_at' => now()->subHour(),
            'delivered_at' => now()->subMinutes(5),
        ]);

        $driver ??= Driver::factory()->approved()->create();

        Delivery::create([
            'order_id' => $order->id,
            'driver_id' => $driver->id,
            'stage' => DeliveryStage::Delivered,
            'branch_h3' => $this->branch->h3_cell,
            'customer_h3' => $this->branch->h3_cell,
            'payout_centimes' => 200000,
            'delivered_at' => now()->subMinutes(5),
        ]);

        return $order;
    }
}
