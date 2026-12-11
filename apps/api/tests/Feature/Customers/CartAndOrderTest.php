<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CartValidator;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Customers\OrderPlacement;
use App\Application\Menus\AvailabilityService;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\LoyaltyEntry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class CartAndOrderTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private const FAR_AWAY = [-4.3667, 15.3667];

    private Branch $branch;

    private MenuItem $burger;

    private MenuItemModifier $cheese;

    private Customer $customer;

    private CustomerAddress $address;

    private CartValidator $cart;

    private OrderPlacement $orders;

    private LoyaltyLedger $loyalty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));

        $this->cart = app(CartValidator::class);
        $this->orders = app(OrderPlacement::class);
        $this->loyalty = app(LoyaltyLedger::class);

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Gombe',
        ]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')
                ->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Lab Classic',
            'price_centimes' => 850000,
        ]);

        $group = MenuItemModifierGroup::create([
            'menu_item_id' => $this->burger->id,
            'name' => 'Extras',
            'min_select' => 0,
            'max_select' => 3,
        ]);

        $this->cheese = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $group->id,
            'name' => 'Extra cheese',
            'price_delta_centimes' => 100000,
        ]);

        $this->customer = Customer::factory()->create(['phone' => '+243850000001']);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create([
            'customer_id' => $this->customer->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function line(int $quantity = 1, array $modifierIds = []): array
    {
        return [
            'item_id' => $this->burger->public_id,
            'quantity' => $quantity,
            'modifier_ids' => $modifierIds,
        ];
    }

    // --- Pricing ---------------------------------------------------------------

    #[Test]
    public function the_cart_is_priced_from_the_database_not_from_the_app(): void
    {
        $result = $this->cart->validate($this->branch, [$this->line(2)], ...self::HOME);

        $this->assertSame(1700000, $result['subtotal_centimes']);
        $this->assertSame(850000, $result['lines'][0]['unit_price_centimes']);
        $this->assertTrue($result['orderable']);
    }

    #[Test]
    public function modifiers_are_priced_and_added(): void
    {
        $result = $this->cart->validate(
            $this->branch,
            [$this->line(1, [$this->cheese->public_id])],
            ...self::HOME,
        );

        $this->assertSame(950000, $result['subtotal_centimes']);
        $this->assertCount(1, $result['lines'][0]['modifiers']);
    }

    #[Test]
    public function a_modifier_belonging_to_another_item_is_reported_not_quietly_dropped(): void
    {
        $other = MenuItem::factory()->create([
            'menu_category_id' => $this->burger->menu_category_id,
            'name' => 'Something else',
        ]);
        $otherGroup = MenuItemModifierGroup::create([
            'menu_item_id' => $other->id, 'name' => 'Other', 'min_select' => 0, 'max_select' => 1,
        ]);
        $foreign = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $otherGroup->id,
            'name' => 'Not for this item',
            'price_delta_centimes' => -800000,
        ]);

        $result = $this->cart->validate(
            $this->branch,
            [$this->line(1, [$foreign->public_id])],
            ...self::HOME,
        );

        // The shape a tampered cart takes: a cheap item wearing an expensive
        // item's discount. Never priced - and no longer dropped in silence,
        // because a total the customer cannot explain is its own problem.
        $this->assertSame(850000, $result['subtotal_centimes']);
        $this->assertCount(0, $result['lines'][0]['modifiers']);
        $this->assertFalse($result['orderable']);
        $this->assertSame('modifier_unknown', $result['changes'][0]['type']);
    }

    #[Test]
    public function the_delivery_fee_has_a_ceiling(): void
    {
        config(['orders.delivery_fee_max_centimes' => 200000]);

        $result = $this->cart->validate($this->branch, [$this->line(1)], -4.3667, 15.3667);

        // Audit NF-025: it no longer grows without limit with the distance.
        $this->assertSame(200000, $result['delivery_fee_centimes']);
    }

    #[Test]
    public function a_large_negative_option_never_makes_a_line_negative(): void
    {
        $discount = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->cheese->menu_item_modifier_group_id,
            'name' => 'Mistyped discount',
            'price_delta_centimes' => -9000000,
        ]);

        $result = $this->cart->validate($this->branch, [$this->line(2, [$discount->public_id])], ...self::HOME);

        // Audit G-173: floored at zero instead of a negative total (and then
        // a server error from the database rule).
        $this->assertSame(0, $result['lines'][0]['unit_price_centimes']);
        $this->assertSame(0, $result['subtotal_centimes']);
        $this->assertGreaterThanOrEqual(0, $result['total_centimes']);
    }

    #[Test]
    public function a_price_that_moved_is_reported_rather_than_absorbed(): void
    {
        $result = $this->cart->validate(
            $this->branch,
            [$this->line(1)],
            ...self::HOME,
            clientSubtotalCentimes: 700000,
        );

        // The customer agreed to a number. Charging a different one without
        // saying so is what makes people stop trusting an app.
        $this->assertFalse($result['orderable']);
        $this->assertSame('price_changed', $result['changes'][0]['type']);
        $this->assertSame(850000, $result['subtotal_centimes']);
    }

    #[Test]
    public function quantities_are_clamped_to_something_sane(): void
    {
        $result = $this->cart->validate($this->branch, [$this->line(9999)], ...self::HOME);

        $this->assertSame(50, $result['lines'][0]['quantity']);
    }

    #[Test]
    public function the_delivery_fee_grows_with_distance(): void
    {
        $near = $this->cart->validate($this->branch, [$this->line()], ...self::HOME);

        // Same branch, a customer further away - still within coverage because
        // this branch has no zone.
        $far = $this->cart->validate($this->branch, [$this->line()], ...self::FAR_AWAY);

        $this->assertGreaterThan($near['delivery_fee_centimes'], $far['delivery_fee_centimes']);
    }

    // --- Availability and coverage -----------------------------------------------

    #[Test]
    public function a_sold_out_item_is_reported_and_left_out(): void
    {
        // Asserts the English wording; the API's default language is French.
        app()->setLocale('en');

        app(AvailabilityService::class)
            ->set($this->branch, $this->burger, Availability::OutOfStockUntilOpen);

        $second = MenuItem::factory()->create([
            'menu_category_id' => $this->burger->menu_category_id,
            'name' => 'Fries',
            'price_centimes' => 300000,
        ]);

        $result = $this->cart->validate($this->branch, [
            $this->line(),
            ['item_id' => $second->public_id, 'quantity' => 1],
        ], ...self::HOME);

        $this->assertFalse($result['orderable']);
        $this->assertSame('unavailable', $result['changes'][0]['type']);
        $this->assertStringContainsString('Sold out', $result['changes'][0]['detail']);
        // The rest of the cart survives.
        $this->assertCount(1, $result['lines']);
    }

    #[Test]
    public function a_cart_with_nothing_available_is_refused(): void
    {
        app(AvailabilityService::class)
            ->set($this->branch, $this->burger, Availability::Hidden);

        $this->expectException(DomainException::class);
        $this->cart->validate($this->branch, [$this->line()], ...self::HOME);
    }

    #[Test]
    public function a_branch_that_cannot_reach_the_address_blocks_the_cart(): void
    {
        $zone = DeliveryZone::create(['name' => 'Gombe only', 'active' => true]);
        DeliveryZoneCell::create([
            'delivery_zone_id' => $zone->id,
            'h3_cell' => app(H3Index::class)
                ->latLngToCell(self::HOME[0], self::HOME[1], (int) config('dispatch.h3.resolution')),
        ]);
        $this->branch->forceFill(['delivery_zone_id' => $zone->id])->save();

        try {
            $this->cart->validate($this->branch->fresh(), [$this->line()], ...self::FAR_AWAY);
            $this->fail('A branch out of coverage must block checkout.');
        } catch (DomainException $e) {
            // Blocked, and explained - never silently emptied.
            $this->assertSame('OUTSIDE_DELIVERY_AREA', $e->errorCode->value);
            $this->assertSame('out_of_coverage', $e->details['hint']);
        }
    }

    #[Test]
    public function a_closed_branch_is_reported_before_the_customer_pays(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-29 23:30:00', 'UTC'));

        $result = $this->cart->validate($this->branch, [$this->line()], ...self::HOME);

        $this->assertFalse($result['orderable']);
        $this->assertSame('branch_closed', $result['changes'][0]['type']);
    }

    #[Test]
    public function a_suspended_restaurant_refuses_outright(): void
    {
        $this->branch->restaurant->forceFill(['status' => 'suspended'])->save();

        $this->expectException(DomainException::class);
        $this->cart->validate($this->branch->fresh(), [$this->line()], ...self::HOME);
    }

    // --- Order placement ----------------------------------------------------------

    #[Test]
    public function placing_an_order_records_the_priced_lines(): void
    {
        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address,
            [$this->line(2, [$this->cheese->public_id])],
            'key-1',
        );

        $this->assertSame(1900000, $order->subtotal_centimes);
        $this->assertGreaterThan(0, $order->delivery_fee_centimes);
        $this->assertCount(1, $order->items);
        $this->assertSame(2, $order->items->first()->quantity);
        $this->assertCount(1, $order->items->first()->modifiers);
    }

    #[Test]
    public function the_same_key_returns_the_same_order_rather_than_a_second(): void
    {
        $first = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'double-tap',
        );

        $second = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'double-tap',
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function five_retries_of_a_lost_response_create_one_order(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->orders->place(
                $this->customer, $this->branch, $this->address, [$this->line()], 'retry-key',
            );
        }

        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
    }

    #[Test]
    public function a_competing_request_that_wins_the_insert_is_returned_not_an_error(): void
    {
        /*
         * The race the index exists for.
         *
         * Both requests read no existing order, both go on to insert. The
         * early-return check above cannot catch this - it has already passed
         * for both by the time either writes. Here the competing order is
         * written from inside the creating hook, so it lands in the window
         * between this request's check and its own insert.
         */
        $planted = false;

        // Planted while this request is still pricing the cart - before it
        // opens its own transaction, exactly as a competing request that
        // committed a moment earlier would appear.
        DB::listen(function ($query) use (&$planted): void {
            if ($planted || ! str_contains($query->sql, '"menu_items"')) {
                return;
            }
            $planted = true;

            DB::table('orders')->insert([
                'public_id' => (string) Str::uuid(),
                'reference' => 'RACE-1',
                'branch_id' => $this->branch->id,
                'customer_id' => $this->customer->id,
                'customer_address_id' => $this->address->id,
                'idempotency_key' => 'contended',
                'status' => 'placed',
                'subtotal_centimes' => 850000,
                'delivery_fee_centimes' => 150000,
                'discount_centimes' => 0,
                'loyalty_points_redeemed' => 0,
                'total_centimes' => 1000000,
                'allowed_vehicle_types' => json_encode(['moto']),
                'placed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'contended',
        );

        // The loser is handed the winner's order, not a duplicate-key error.
        $this->assertSame('RACE-1', $order->reference);
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function a_different_key_is_a_different_order(): void
    {
        $first = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'first');
        $first->forceFill(['status' => 'delivered'])->save();

        $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'second');

        // Somebody ordering twice is not a bug.
        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function one_order_more_than_the_cap_is_refused_by_name(): void
    {
        config(['orders.max_active_per_customer' => 1]);

        $first = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'first');

        try {
            $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'second');
            $this->fail('An order beyond the cap should be refused.');
        } catch (DomainException $e) {
            // Named, and carrying the order already in flight, so the app can
            // offer to open it rather than just saying no.
            $this->assertSame('ORDER_ALREADY_ACTIVE', $e->errorCode->value);
            $this->assertSame($first->public_id, $e->details['order_id']);
            $this->assertSame(1, $e->details['limit']);
        }

        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function a_few_orders_may_be_on_the_way_at_once(): void
    {
        $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'first');
        $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'second');

        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function a_cancelled_order_does_not_block_the_next_one(): void
    {
        config(['orders.max_active_per_customer' => 1]);

        $first = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'first');
        $first->forceFill(['status' => 'cancelled'])->save();

        $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'second');

        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function the_same_key_from_a_different_customer_is_their_own_order(): void
    {
        $other = Customer::factory()->create(['phone' => '+243850000002']);
        $otherAddress = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $other->id]);

        $mine = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'shared');
        $theirs = $this->orders->place($other, $this->branch, $otherAddress, [$this->line()], 'shared');

        // Keys are scoped per customer: two people generating the same key must
        // not collapse into one order.
        $this->assertNotSame($mine->id, $theirs->id);
        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function changed_prices_block_placement_until_the_customer_looks(): void
    {
        app(AvailabilityService::class)
            ->set($this->branch, $this->burger, Availability::OutOfStockUntilOpen);

        $fries = MenuItem::factory()->create([
            'menu_category_id' => $this->burger->menu_category_id,
            'name' => 'Fries',
            'price_centimes' => 300000,
        ]);

        try {
            $this->orders->place($this->customer, $this->branch, $this->address, [
                $this->line(),
                ['item_id' => $fries->public_id, 'quantity' => 1],
            ], 'k');
            $this->fail('An order with changed items must not be placed silently.');
        } catch (DomainException $e) {
            $this->assertSame('confirm_changes', $e->details['hint']);
        }

        $this->assertSame(0, Order::count());
    }

    // --- Loyalty -------------------------------------------------------------------

    #[Test]
    public function a_new_customer_has_no_points(): void
    {
        // Not a seeded 12,450. A balance is the sum of a ledger nobody has
        // written to yet.
        $this->assertSame(0, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function placing_an_order_earns_nothing(): void
    {
        $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'k');

        // Earning at checkout would mean clawing points back from someone whose
        // order was later cancelled through no fault of theirs.
        $this->assertSame(0, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function points_are_earned_once_the_order_is_delivered(): void
    {
        $order = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'k');
        $order->forceFill(['status' => 'delivered'])->save();

        $entry = $this->loyalty->earnForDelivered($order->fresh());

        $this->assertNotNull($entry);
        $this->assertSame('earned', $entry->reason);
        $this->assertGreaterThan(0, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function a_repeated_completion_awards_once(): void
    {
        $order = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'k');
        $order->forceFill(['status' => 'delivered'])->save();

        for ($i = 0; $i < 5; $i++) {
            $this->loyalty->earnForDelivered($order->fresh());
        }

        // Guaranteed by a partial unique index, not by the check above it.
        $this->assertSame(1, LoyaltyEntry::where('reason', 'earned')->count());
    }

    #[Test]
    public function an_undelivered_order_earns_nothing(): void
    {
        $order = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'k');

        $this->assertNull($this->loyalty->earnForDelivered($order));

        $order->forceFill(['status' => 'cancelled'])->save();
        $this->assertNull($this->loyalty->earnForDelivered($order->fresh()));
    }

    #[Test]
    public function points_are_never_spent_unless_the_customer_asks(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 500,
        ]);

        $order = $this->orders->place($this->customer, $this->branch, $this->address, [$this->line()], 'k');

        // A balance is the customer's to keep. Nothing spends it for them.
        $this->assertSame(0, $order->loyalty_points_redeemed);
        $this->assertSame(500, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function chosen_points_are_redeemed_with_the_order(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'k',
            loyaltyPointsToRedeem: 200,
        );

        $this->assertSame(200, $order->loyalty_points_redeemed);
        $this->assertSame(20000, $order->discount_centimes);
        $this->assertSame(800, $this->loyalty->balanceFor($this->customer));
        $this->assertLessThan(
            $order->subtotal_centimes + $order->delivery_fee_centimes,
            $order->total_centimes,
        );
    }

    #[Test]
    public function only_the_points_the_capped_discount_uses_are_spent(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 100000,
        ]);

        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'k',
            loyaltyPointsToRedeem: 100000,
        );

        // The discount stops at the food total; the rest stays with the customer.
        $this->assertLessThanOrEqual($order->subtotal_centimes, $order->discount_centimes);
        $this->assertSame(intdiv($order->discount_centimes, 100), $order->loyalty_points_redeemed);
        $this->assertSame(100000 - $order->loyalty_points_redeemed, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function cancelling_an_order_gives_the_spent_points_back(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'k',
            loyaltyPointsToRedeem: 200,
        );
        $this->assertSame(800, $this->loyalty->balanceFor($this->customer));

        app(OrderStateMachine::class)
            ->transition($order, OrderStatus::Cancelled, null, 'Customer called');

        $this->assertSame(1000, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function spending_more_points_than_you_have_creates_no_order(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 50,
        ]);

        try {
            $this->orders->place(
                $this->customer, $this->branch, $this->address, [$this->line()], 'k',
                loyaltyPointsToRedeem: 5000,
            );
            $this->fail('It should refuse.');
        } catch (DomainException $e) {
            $this->assertArrayHasKey('points', $e->details);
        }

        // The spend and the order are one transaction: neither happened.
        $this->assertSame(0, Order::count());
        $this->assertSame(50, $this->loyalty->balanceFor($this->customer));
    }

    #[Test]
    public function the_ledger_cannot_be_rewritten(): void
    {
        $entry = LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 100,
        ]);

        $this->expectException(\LogicException::class);
        $entry->update(['points' => 99999]);
    }

    #[Test]
    public function a_reversal_returns_points_spent_on_an_order(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        $order = $this->orders->place(
            $this->customer, $this->branch, $this->address, [$this->line()], 'k',
            loyaltyPointsToRedeem: 300,
        );

        $this->assertSame(700, $this->loyalty->balanceFor($this->customer));

        $this->loyalty->reverse($order, 'Order cancelled');

        $this->assertSame(1000, $this->loyalty->balanceFor($this->customer));
    }
}
