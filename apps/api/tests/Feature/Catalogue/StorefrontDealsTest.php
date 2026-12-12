<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\DiscountCode;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The customer app's "Browse & menu" and "Deals" data: the delivery fee and
 * minimum on each restaurant row, the advertised discount codes, the Offers
 * list best deal first, and "Your usual" on Home.
 */
final class StorefrontDealsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function restaurants(string $path = 'restaurants'): array
    {
        return $this->getJson("/api/v1/customer/{$path}?lat=".self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->json('data.restaurants');
    }

    /** @return array<string, mixed> */
    private function row(string $name, string $path = 'restaurants'): array
    {
        foreach ($this->restaurants($path) as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }
        $this->fail("{$name} is not in /customer/{$path}");
    }

    private function code(array $overrides = []): DiscountCode
    {
        return DiscountCode::create($overrides + [
            'code' => 'LAB20', 'kind' => 'percent', 'percent_bps' => 2000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
            'advertised' => true, 'restaurant_id' => $this->restaurant->id,
        ]);
    }

    /** A second restaurant, open all week, next to the first. */
    private function neighbour(string $name): Branch
    {
        $restaurant = Restaurant::factory()->create(['name' => $name]);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => $name]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $branch->id]);
        }

        return $branch;
    }

    // --- The fee and the minimum on each row ---------------------------------

    #[Test]
    public function each_row_carries_the_delivery_fee_to_this_point_and_the_minimum(): void
    {
        $row = $this->row('Burger Lab');

        // No rule set: the configured base fee, next door.
        $this->assertSame((int) config('orders.delivery_fee_base_centimes'), $row['delivery_fee_centimes']);
        $this->assertFalse($row['free_delivery']);
        $this->assertNull($row['minimum_order_centimes']);
        $this->assertSame([], $row['offers']);

        DeliveryFeeRule::create([
            'name' => 'Kinshasa', 'base_fee_centimes' => 0, 'per_ring_centimes' => 0,
            'minimum_order_centimes' => 500000, 'small_order_threshold_centimes' => 1500000,
            'small_order_fee_centimes' => 100000, 'currency' => 'CDF', 'active' => true,
        ]);

        // Saving the rule makes the cached list stale at once.
        $row = $this->row('Burger Lab');
        $this->assertSame(0, $row['delivery_fee_centimes']);
        $this->assertTrue($row['free_delivery']);
        $this->assertSame(500000, $row['minimum_order_centimes']);
        $this->assertSame(1500000, $row['small_order_threshold_centimes']);
        $this->assertSame(100000, $row['small_order_fee_centimes']);
    }

    // --- Advertised codes ----------------------------------------------------

    #[Test]
    public function only_advertised_codes_open_to_this_restaurant_now_are_shown(): void
    {
        $this->code();
        $this->code(['code' => 'SECRET50', 'percent_bps' => 5000, 'advertised' => false]);
        $this->code(['code' => 'ENDED', 'ends_at' => now()->subMinute()]);
        $this->code(['code' => 'LATER', 'starts_at' => now()->addDay()]);
        $this->code(['code' => 'USEDUP', 'max_uses_total' => 3, 'uses_count' => 3]);
        $this->code(['code' => 'OFF', 'active' => false]);
        $other = $this->neighbour('Pizza Place');
        $this->code(['code' => 'PIZZA10', 'percent_bps' => 1000, 'restaurant_id' => $other->restaurant_id]);
        // For every restaurant: not one restaurant's offer (plan F4).
        $this->code(['code' => 'ALL5K', 'kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 500000, 'restaurant_id' => null]);

        $offers = $this->row('Burger Lab')['offers'];

        $this->assertSame(['LAB20'], array_column($offers, 'code'));
        $this->assertSame('percent_off', $offers[0]['kind']);
        $this->assertSame(2000, $offers[0]['percent_bps']);
        $this->assertSame(2000, $offers[0]['saving_bps']);
        $this->assertSame(['PIZZA10'], array_column($this->row('Pizza Place')['offers'], 'code'));
    }

    #[Test]
    public function an_amount_off_ranks_by_its_share_of_a_typical_bag(): void
    {
        $this->code();
        $this->code(['code' => 'LAB5K', 'kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 500000]);

        $offers = $this->row('Burger Lab')['offers'];

        // 5 000 FC is 25% of a typical 20 000 FC bag: ahead of 20% off.
        $this->assertSame(['LAB5K', 'LAB20'], array_column($offers, 'code'));
        $this->assertSame('amount_off', $offers[0]['kind']);
        $this->assertSame(2500, $offers[0]['saving_bps']);
    }

    #[Test]
    public function a_ceiling_on_a_percentage_ranks_it_by_what_it_can_really_save(): void
    {
        // 50% off, but never more than 2 000 FC: 10% of a typical bag.
        $this->code(['code' => 'HALF', 'percent_bps' => 5000, 'max_discount_minor' => 200000]);
        $this->code(['code' => 'FIFTEEN', 'percent_bps' => 1500]);

        $this->assertSame(['FIFTEEN', 'HALF'], array_column($this->row('Burger Lab')['offers'], 'code'));
    }

    // --- The Offers list -----------------------------------------------------

    #[Test]
    public function the_offers_list_holds_only_deals_best_first(): void
    {
        $promoted = $this->neighbour('Promoted Grill');
        Promotion::factory()->create(['restaurant_id' => $promoted->restaurant_id]);
        $plain = $this->neighbour('Plain Cafe');
        $big = $this->neighbour('Big Deal');
        $this->code(['code' => 'BIG30', 'percent_bps' => 3000, 'restaurant_id' => $big->restaurant_id]);
        $this->code(['code' => 'LAB10', 'percent_bps' => 1000]);

        $names = array_column($this->restaurants('offers'), 'name');

        $this->assertSame(['Big Deal', 'Burger Lab', 'Promoted Grill'], $names);
        $this->assertNotContains($plain->restaurant->name, $names);
        // Every restaurant is still in the full list.
        $this->assertCount(4, $this->restaurants());
    }

    #[Test]
    public function free_delivery_counts_as_a_deal(): void
    {
        $zone = DeliveryZone::create(['name' => 'Free', 'active' => true]);
        $free = $this->neighbour('Free Wings');
        foreach (app(H3Index::class)->gridDisk((string) $free->h3_cell, 20) as $cell) {
            DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => $cell]);
        }
        $free->forceFill(['delivery_zone_id' => $zone->id])->save();
        DeliveryFeeRule::create([
            'name' => 'Free zone', 'delivery_zone_id' => $zone->id, 'base_fee_centimes' => 0,
            'per_ring_centimes' => 0, 'currency' => 'CDF', 'active' => true,
        ]);

        $offers = $this->restaurants('offers');

        $this->assertSame(['Free Wings'], array_column($offers, 'name'));
        $this->assertTrue($offers[0]['free_delivery']);
    }

    // --- Admin ---------------------------------------------------------------

    #[Test]
    public function an_administrator_chooses_which_codes_are_advertised(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'noel', 'kind' => 'percent', 'percent_bps' => 1500, 'currency' => 'CDF',
            'restaurant_id' => $this->restaurant->public_id,
            'starts_at' => now()->subMinute()->toIso8601String(), 'max_uses_per_customer' => 1,
        ], ['Idempotency-Key' => 'adv-1'])->assertCreated()
            ->assertJsonPath('data.advertised', false)
            ->json('data.id');

        $this->assertSame([], $this->row('Burger Lab')['offers']);

        $this->actingAs($this->admin)->patchJson('/api/v1/admin/discount-codes/'.$id, ['advertised' => true])
            ->assertOk()->assertJsonPath('data.advertised', true);

        $this->app['auth']->forgetGuards();
        $this->assertSame(['NOEL'], array_column($this->row('Burger Lab')['offers'], 'code'));
    }

    // --- Your usual ----------------------------------------------------------

    #[Test]
    public function your_usual_lists_dishes_delivered_at_least_twice_with_their_options(): void
    {
        $group = MenuItemModifierGroup::factory()->create(['menu_item_id' => $this->dish->id, 'name' => 'Sauce']);
        $bbq = MenuItemModifier::factory()->create(['menu_item_modifier_group_id' => $group->id, 'name' => 'BBQ']);
        $fries = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Fries']);
        $gone = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Old special']);

        $line = function (array $attributes, string $item, int $quantity = 1, ?MenuItemModifier $modifier = null): void {
            $order = $this->deliveredOrder($attributes);
            $menuItem = MenuItem::withTrashed()->where('name', $item)->firstOrFail();
            $row = OrderItem::create([
                'order_id' => $order->id, 'menu_item_id' => $menuItem->id, 'name' => $item,
                'unit_price_centimes' => 850000, 'quantity' => $quantity, 'line_total_centimes' => 850000 * $quantity,
            ]);
            if ($modifier !== null) {
                OrderItemModifier::create(['order_item_id' => $row->id, 'menu_item_modifier_id' => $modifier->id, 'name' => 'BBQ', 'price_delta_centimes' => 0]);
            }
        };

        // The burger with BBQ three times, the last time two of them.
        $line(['placed_at' => now()->subDays(20)], 'Lab Classic', 1, $bbq);
        $line(['placed_at' => now()->subDays(10)], 'Lab Classic', 1, $bbq);
        $line(['placed_at' => now()->subDays(2)], 'Lab Classic', 2, $bbq);
        // The plain burger once: a single order is not a habit.
        $line(['placed_at' => now()->subDays(3)], 'Lab Classic');
        // Fries twice, once on an order that was cancelled.
        $line(['placed_at' => now()->subDays(4)], 'Fries');
        $line(['placed_at' => now()->subDays(5), 'status' => OrderStatus::Cancelled], 'Fries');
        // Twice, but it has left the menu.
        $line(['placed_at' => now()->subDays(6)], 'Old special');
        $line(['placed_at' => now()->subDays(7)], 'Old special');
        $gone->delete();
        // Twice, long ago.
        $line(['placed_at' => now()->subDays(300)], 'Fries');

        $usual = $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/usual')
            ->assertOk()->json('data');

        $this->assertCount(1, $usual);
        $this->assertSame($this->dish->public_id, $usual[0]['item_id']);
        $this->assertSame($this->branch->public_id, $usual[0]['branch_id']);
        $this->assertSame([['id' => $bbq->public_id, 'name' => 'BBQ']], $usual[0]['modifiers']);
        $this->assertSame(3, $usual[0]['times_ordered']);
        $this->assertSame(2, $usual[0]['quantity']);
        $this->assertSame('Burger Lab', $usual[0]['restaurant']);

        // Somebody else's orders are not theirs.
        $stranger = Customer::factory()->create(['phone' => '+243850000099']);
        $this->actingAs($this->customerUser($stranger))->getJson('/api/v1/customer/orders/usual')
            ->assertOk()->assertJsonPath('data', []);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/customer/orders/usual')->assertUnauthorized();
    }
}
