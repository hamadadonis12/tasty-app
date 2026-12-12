<?php

declare(strict_types=1);

namespace Tests\Feature\Promotions;

use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Application\Orders\OrderStateMachine;
use App\Application\Promotions\OfferPricing;
use App\Application\Promotions\OfferService;
use App\Application\Settlements\SettlementGenerator;
use App\Domain\Accounts\Role;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferReview;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Offer;
use App\Models\OfferRedemption;
use App\Models\Order;
use App\Models\RestaurantUser;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Offers a restaurant runs itself (restaurant portal, "Offers"): made in the
 * portal, applied by themselves at checkout, paid by the restaurant.
 */
final class RestaurantOffersTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 3 December, 11:00 in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function offer(array $overrides = []): Offer
    {
        return Offer::create($overrides + [
            'restaurant_id' => $this->restaurant->id,
            'name' => 'Test offer',
            'kind' => OfferKind::Percent,
            'percent_bps' => 2000,
            'currency' => 'CDF',
            'scope' => OfferScope::Menu,
            'starts_at' => now()->subDay(),
            'state' => PromotionState::Active,
            'review_status' => OfferReview::Approved,
        ]);
    }

    /** @param  list<array<string, mixed>>|null  $lines */
    private function place(?Customer $customer = null, string $key = 'o-1', ?array $lines = null, ?string $code = null): Order
    {
        $customer ??= $this->customer;
        $lines ??= [['item_id' => $this->dish->public_id, 'quantity' => 2]];
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $lines, ...self::HOME);

        return app(OrderPlacement::class)->place($customer, $this->branch, CustomerAddress::where('customer_id', $customer->id)->firstOrFail(),
            $lines, $key, clientTotalCentimes: $quote['total_centimes'], discountCode: $code);
    }

    private function url(string $path = ''): string
    {
        return '/api/v1/owner/branches/'.$this->branch->public_id.'/offers'.$path;
    }

    #[Test]
    public function an_owner_previews_creates_pauses_and_ends_an_offer(): void
    {
        $body = ['name' => 'Lunch deal', 'kind' => 'percent', 'percent_bps' => 1500, 'min_subtotal_minor' => 1000000,
            'max_discount_minor' => 300000, 'applies_to' => 'restaurant', 'max_uses_per_customer' => 2];

        // The preview is the customers' text, and saves nothing.
        $this->actingAs($this->owner)->postJson($this->url('/preview'), $body)
            ->assertOk()
            ->assertJsonPath('data.headline', '15% off the whole menu')
            ->assertJsonPath('data.conditions.0', 'On orders of 10 000 FC or more')
            ->assertJsonPath('data.conditions.1', 'Up to 3 000 FC off');
        $this->assertSame(0, Offer::count());

        $id = $this->actingAs($this->owner)->postJson($this->url(), $body, ['Idempotency-Key' => 'offer-1'])
            ->assertCreated()
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.review_status', 'approved')
            ->assertJsonPath('data.live_now', true)
            ->assertJsonPath('data.branch', null)
            ->json('data.id');

        $this->actingAs($this->owner)->getJson($this->url())->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta.require_approval', false);

        $this->actingAs($this->owner)->postJson($this->url("/{$id}/state"), ['state' => 'paused'], ['Idempotency-Key' => 's-1'])
            ->assertOk()->assertJsonPath('data.state', 'paused')->assertJsonPath('data.live_now', false);
        $this->actingAs($this->owner)->postJson($this->url("/{$id}/state"), ['state' => 'stopped'], ['Idempotency-Key' => 's-2'])
            ->assertOk()->assertJsonPath('data.state', 'stopped');
        // Ended is ended.
        $this->actingAs($this->owner)->patchJson($this->url("/{$id}"), ['percent_bps' => 2000])->assertStatus(422);
        $this->actingAs($this->owner)->postJson($this->url("/{$id}/state"), ['state' => 'active'], ['Idempotency-Key' => 's-3'])->assertStatus(422);
    }

    #[Test]
    public function dates_typed_without_an_offset_are_on_the_branch_clock(): void
    {
        $this->branch->forceFill(['timezone' => 'Africa/Lubumbashi'])->save();

        $this->actingAs($this->owner)->postJson($this->url(), ['name' => 'Weekend', 'kind' => 'free_delivery',
            'starts_at' => '2026-12-05T18:00', 'ends_at' => '2026-12-06T23:59'], ['Idempotency-Key' => 'tz-1'])
            ->assertCreated()->assertJsonPath('data.state', 'scheduled')
            // Shown back on the branch's clock, as the form types it.
            ->assertJsonPath('data.starts_at', '2026-12-05T18:00:00+02:00');

        $offer = Offer::firstOrFail();
        // 18:00 in Lubumbashi (UTC+2) is 16:00 UTC.
        $this->assertSame('2026-12-05 16:00:00', $offer->getAttribute('starts_at')->utc()->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_form_is_checked_against_the_restaurants_own_menu(): void
    {
        $elsewhere = MenuItem::factory()->create();

        $this->actingAs($this->owner)->postJson($this->url(), ['name' => 'Bad', 'kind' => 'percent', 'percent_bps' => 1000,
            'scope' => 'items', 'target_ids' => [$elsewhere->public_id]], ['Idempotency-Key' => 'b-1'])
            ->assertStatus(422)->assertJsonPath('error.details.target_ids.0', 'Choose dishes from your own menu.');

        $this->actingAs($this->owner)->postJson($this->url(), ['name' => 'Bad', 'kind' => 'percent', 'percent_bps' => 9500], ['Idempotency-Key' => 'b-2'])
            ->assertStatus(422);

        $this->actingAs($this->owner)->postJson($this->url(), ['name' => 'Bad', 'kind' => 'fixed', 'amount_minor' => 500000,
            'schedule' => [['days' => [1], 'from' => '17:00', 'to' => '14:00']]], ['Idempotency-Key' => 'b-3'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['schedule']]]);
    }

    #[Test]
    public function a_percent_offer_comes_off_the_food_before_a_discount_code_and_is_counted(): void
    {
        $offer = $this->offer(['max_uses_per_customer' => 1]);

        $order = $this->place();

        // 20% of 17 000 FC.
        $this->assertSame(340000, $order->getAttribute('offer_discount_centimes'));
        $this->assertSame(340000, $order->discount_centimes);
        $this->assertSame($offer->id, (int) $order->getAttribute('offer_id'));
        $this->assertSame('percent', $order->getAttribute('offer_terms')['kind']);
        app()->setLocale('en');
        $this->assertSame('20% off the whole menu', OfferPricing::headlineFor($order->getAttribute('offer_terms')));
        $this->assertSame($order->subtotal_centimes + $order->delivery_fee_centimes - 340000, $order->total_centimes);
        $this->assertSame(1, $offer->fresh()->uses_count);
        $this->assertSame(1, OfferRedemption::where('order_id', $order->id)->where('status', 'applied')->count());

        // Once per customer: the next order pays full price.
        Order::whereKey($order->id)->update(['status' => 'delivered', 'delivered_at' => now()]);
        $this->assertSame(0, $this->place(key: 'o-2')->getAttribute('offer_discount_centimes'));
    }

    #[Test]
    public function a_cancelled_order_gives_the_use_back(): void
    {
        $offer = $this->offer(['max_uses_total' => 1]);
        $order = $this->place();
        $this->assertSame(1, $offer->fresh()->uses_count);

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);

        $this->assertSame(0, $offer->fresh()->uses_count);
        $this->assertSame('released', OfferRedemption::where('order_id', $order->id)->value('status'));
        $this->assertSame(340000, $this->place(key: 'o-2')->getAttribute('offer_discount_centimes'));
    }

    #[Test]
    public function the_best_offer_wins_and_only_one_applies(): void
    {
        $drinks = MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Drinks']);
        $soda = MenuItem::factory()->create(['menu_category_id' => $drinks->id, 'name' => 'Soda', 'price_centimes' => 200000]);

        $this->offer(['percent_bps' => 1000]);                              // 10% of 37 000 = 3 700
        $this->offer(['kind' => OfferKind::Fixed, 'percent_bps' => 0, 'amount_minor' => 500000,
            'scope' => OfferScope::Categories, 'target_ids' => [$drinks->id]]); // capped at the drinks: 4 000
        $best = $this->offer(['kind' => OfferKind::BuyXGetY, 'percent_bps' => 0, 'buy_quantity' => 2, 'get_quantity' => 1,
            'scope' => OfferScope::Items, 'target_ids' => [$this->dish->id]]); // 3 burgers: one free = 8 500

        $order = $this->place(lines: [
            ['item_id' => $this->dish->public_id, 'quantity' => 3],
            ['item_id' => $soda->public_id, 'quantity' => 2],
        ]);

        $this->assertSame($best->id, (int) $order->getAttribute('offer_id'));
        $this->assertSame(850000, $order->getAttribute('offer_discount_centimes'));
        $this->assertSame(1, OfferRedemption::count());
    }

    #[Test]
    public function buy_x_get_y_frees_the_cheapest_in_each_full_group(): void
    {
        $lines = [
            ['quantity' => 2, 'line_total_centimes' => 2000],  // 1 000 each
            ['quantity' => 3, 'line_total_centimes' => 1500],  // 500 each
        ];

        // Buy 2 get 1: units 1000, 1000, 500 | 500, 500 -> one full group, 500 free.
        $this->assertSame(500, OfferPricing::freeUnits($lines, 2, 1));
        // Buy 1 get 1: 1000,1000 | 500,500 | 500 -> 1000 + 500 free.
        $this->assertSame(1500, OfferPricing::freeUnits($lines, 1, 1));
        $this->assertSame(0, OfferPricing::freeUnits($lines, 5, 1));
    }

    #[Test]
    public function free_delivery_is_the_delivery_fee_and_the_restaurant_pays_it_on_its_statement(): void
    {
        $this->offer(['kind' => OfferKind::FreeDelivery, 'percent_bps' => 0]);

        $order = $this->place();
        $fee = (int) $order->delivery_fee_centimes;
        $this->assertGreaterThan(0, $fee);
        $this->assertSame($fee, $order->getAttribute('offer_discount_centimes'));
        $this->assertSame((int) $order->subtotal_centimes, (int) $order->total_centimes - (int) $order->small_order_fee_centimes
            - (int) $order->busy_fee_centimes - ((bool) $order->tax_inclusive ? 0 : (int) $order->tax_centimes));

        // Delivered last week: the statement takes the offer off the restaurant's net.
        $order->forceFill(['status' => OrderStatus::Delivered, 'placed_at' => '2026-11-26 11:00:00', 'delivered_at' => '2026-11-26 12:00:00'])->save();
        $city = City::where('is_default', true)->firstOrFail();
        [$start, $end] = SettlementGenerator::lastWeek($city);
        app(SettlementGenerator::class)->generate($city, $start, $end);

        $line = SettlementLine::where('order_id', $order->id)->firstOrFail();
        $this->assertSame($fee, (int) $line->getAttribute('offer_minor'));
        $this->assertSame((int) $line->getAttribute('gross_minor') - (int) $line->getAttribute('commission_minor') - $fee, (int) $line->getAttribute('net_minor'));
        $this->assertSame($fee, (int) SettlementStatement::where('party_type', 'restaurant')->firstOrFail()->getAttribute('offers_minor'));
    }

    #[Test]
    public function happy_hours_minimum_order_and_dates_are_respected(): void
    {
        // 11:00 in Kinshasa on a Thursday (day 4).
        $offer = $this->offer(['schedule' => [['days' => [4], 'from' => '14:00', 'to' => '17:00']]]);
        $this->assertNull($this->best());

        Carbon::setTestNow(Carbon::parse('2026-12-03 13:30:00', 'UTC')); // 14:30 local
        $this->assertSame(340000, $this->best()['amount_minor'] ?? null);

        $offer->forceFill(['min_subtotal_minor' => 2000000])->save();
        $this->assertNull($this->best());

        $offer->forceFill(['min_subtotal_minor' => 0, 'ends_at' => now()->subMinute(), 'starts_at' => now()->subDay()])->save();
        $this->assertNull($this->best());
    }

    /** @return array<string, mixed>|null */
    private function best(): ?array
    {
        $priced = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [['item_id' => $this->dish->public_id, 'quantity' => 2]], ...self::HOME);

        return app(OfferPricing::class)->best($this->branch->fresh(), $priced['lines'], $priced['subtotal_centimes'],
            $priced['delivery_fee_centimes'], false, 'CDF', $this->customer->id);
    }

    #[Test]
    public function with_approval_switched_on_offers_wait_for_an_administrator(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/offers/settings', ['require_approval' => true])
            ->assertOk()->assertJsonPath('data.require_approval', true);

        $id = $this->actingAs($this->owner)->postJson($this->url(), ['name' => 'Big', 'kind' => 'fixed', 'amount_minor' => 100000],
            ['Idempotency-Key' => 'p-1'])
            ->assertCreated()->assertJsonPath('data.review_status', 'pending')->assertJsonPath('data.state', 'scheduled')
            ->assertJsonPath('data.live_now', false)->json('data.id');

        $this->assertSame(0, $this->place()->getAttribute('offer_discount_centimes'));
        $this->actingAs($this->admin)->getJson('/api/v1/admin/offers')->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.restaurant.name', 'Burger Lab');

        // A rejection needs a reason.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/offers/{$id}/review", ['decision' => 'reject'], ['Idempotency-Key' => 'r-0'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/offers/{$id}/review", ['decision' => 'approve'], ['Idempotency-Key' => 'r-1'])
            ->assertOk()->assertJsonPath('data.review_status', 'approved');
        $this->assertSame(PromotionState::Active, Offer::firstOrFail()->state);

        // Changing what it gives asks again; pausing does not.
        $this->actingAs($this->owner)->patchJson($this->url("/{$id}"), ['amount_minor' => 200000])
            ->assertOk()->assertJsonPath('data.review_status', 'pending');
        $this->actingAs($this->owner)->patchJson($this->url("/{$id}"), ['name' => 'Renamed'])
            ->assertOk()->assertJsonPath('data.review_status', 'pending');
        $this->actingAs($this->owner)->postJson($this->url("/{$id}/state"), ['state' => 'paused'], ['Idempotency-Key' => 'p-2'])->assertOk();
    }

    #[Test]
    public function staff_kept_to_one_branch_make_offers_for_it_only_and_others_are_refused(): void
    {
        $second = Branch::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Limete']);
        $staff = User::factory()->withRole(Role::RestaurantStaff)->create();
        // A manager trusted with the menu, kept to Gombe.
        $staff->givePermissionTo('owner.menu.manage');
        $link = RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);
        $link->branches()->sync([$this->branch->id]);

        $this->actingAs($staff)->postJson($this->url(), ['name' => 'All', 'kind' => 'free_delivery', 'applies_to' => 'restaurant'], ['Idempotency-Key' => 'st-1'])
            ->assertForbidden();
        $this->actingAs($staff)->postJson($this->url(), ['name' => 'Mine', 'kind' => 'free_delivery'], ['Idempotency-Key' => 'st-2'])
            ->assertCreated()->assertJsonPath('data.branch.name', 'Gombe');

        // The other branch's own offer is invisible from this one.
        $theirs = $this->offer(['branch_id' => $second->id]);
        $this->actingAs($this->owner)->patchJson($this->url("/{$theirs->public_id}"), ['name' => 'x'])->assertNotFound();

        // A customer cannot use the owner endpoints.
        $this->actingAs($this->customerUser())->getJson($this->url())->assertNotFound();
    }

    #[Test]
    public function customers_see_live_offers_in_deals_on_the_menu_and_at_checkout(): void
    {
        $this->offer();
        $this->offer(['name' => 'Paused', 'state' => PromotionState::Paused]);
        $this->offer(['name' => 'Waiting', 'review_status' => OfferReview::Pending]);

        $this->getJson('/api/v1/customer/deals')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.headline', '20% off the whole menu')
            ->assertJsonPath('data.0.restaurant.name', 'Burger Lab');
        $this->getJson('/api/v1/customer/deals', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonPath('data.0.headline', '20 % de réduction sur tout le menu');

        $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonCount(1, 'data.offers');

        $response = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('data.offer.amount_centimes', 340000);

        $this->assertSame($response->json('data.total_centimes') - 340000, $response->json('data.payable_total_centimes'));
    }

    #[Test]
    public function deals_for_a_point_list_only_branches_that_deliver_there_with_the_numbers_for_a_badge(): void
    {
        // The customer app's Offers screen and restaurant badges (close-out).
        $this->offer();
        $this->offer(['name' => 'Free', 'kind' => OfferKind::FreeDelivery, 'percent_bps' => 0]);

        $deals = $this->getJson('/api/v1/customer/deals?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonCount(2, 'data')->json('data');
        $byKind = array_column($deals, null, 'kind');
        $this->assertSame(2000, $byKind['percent']['percent_bps']);
        $this->assertSame('CDF', $byKind['percent']['currency']);
        $this->assertSame($this->branch->public_id, $byKind['percent']['branch']['id']);
        $this->assertSame('Free delivery', $byKind['free_delivery']['headline']);

        // Nobody delivers there.
        $this->getJson('/api/v1/customer/deals?lat=-11.66&lng=27.48')->assertOk()->assertJsonCount(0, 'data');
        // Half a point is refused.
        $this->getJson('/api/v1/customer/deals?lat='.self::HOME[0])->assertUnprocessable();
    }

    #[Test]
    public function scheduled_offers_start_and_end_on_time(): void
    {
        $later = $this->offer(['state' => PromotionState::Scheduled, 'starts_at' => now()->addHour()]);
        $ending = $this->offer(['ends_at' => now()->addMinutes(30)]);

        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame(['activated' => 1, 'expired' => 1], app(OfferService::class)->reconcileSchedules());
        $this->assertSame(PromotionState::Active, $later->fresh()->state);
        $this->assertSame(PromotionState::Expired, $ending->fresh()->state);
    }
}
