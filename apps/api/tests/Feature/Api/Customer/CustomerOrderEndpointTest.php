<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Customer;

use App\Application\Customers\CartValidator;
use App\Application\Customers\CustomerAuthService;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Menus\AvailabilityService;
use App\Domain\Menus\Availability;
use App\Domain\Providers\H3Index;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Driver;
use App\Models\LoyaltyEntry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ordering over HTTP.
 *
 * The domain tests prove the rules. These prove the request path enforces them
 * on the wire: that a client cannot send its own totals, cannot reach another
 * customer's order, cannot place two orders with one tap, and never receives a
 * field it has no business seeing.
 */
final class CustomerOrderEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private const FAR_AWAY = [-4.3667, 15.3667];

    private Branch $branch;

    private MenuItem $burger;

    private MenuItemModifier $cheese;

    private Customer $customer;

    private string $token;

    private string $addressId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));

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
            'name' => 'Extras', 'min_select' => 0, 'max_select' => 3,
        ]);
        $this->cheese = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $group->id,
            'name' => 'Extra cheese', 'price_delta_centimes' => 100000,
        ]);

        [$this->customer, $this->token, $this->addressId] = $this->register();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Customer, 1: string, 2: string} */
    private function register(string $phone = '+243850000001', string $email = 'a@example.test'): array
    {
        $auth = app(CustomerAuthService::class);

        $begin = $auth->beginSignup([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => $email,
            'phone' => $phone,
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45, Kintambo',
                'lat' => self::HOME[0],
                'lng' => self::HOME[1],
            ],
        ]);

        $result = $auth->verifySignup($phone, $begin['code'], 'customer-app', $begin['registration_id']);
        $customer = $result['customer'];

        return [$customer, $result['token'], $customer->addresses()->first()->public_id];
    }

    private function headers(?string $token = null, ?string $key = null): array
    {
        /*
         * Each real request builds a fresh application and resolves the caller
         * from scratch. One test process keeps a single application, and the
         * guard caches the first user it resolved - so without this, a second
         * customer's token silently acts as the first customer, and every
         * cross-account test passes for the wrong reason.
         */
        $this->forgetAuthenticatedUser();

        $headers = ['Authorization' => 'Bearer '.($token ?? $this->token)];

        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        return $headers;
    }

    private function cart(int $quantity = 1, array $modifiers = []): array
    {
        return [[
            'item_id' => $this->burger->public_id,
            'quantity' => $quantity,
            'modifier_ids' => $modifiers,
        ]];
    }

    private function orderPayload(array $overrides = []): array
    {
        $payload = array_merge([
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ], $overrides);

        // The bill the customer was shown, as the app sends it (G-155).
        $payload['client_total_centimes'] ??= $this->quotedTotal($payload);

        return $payload;
    }

    private function quotedTotal(array $payload): int
    {
        $address = CustomerAddress::where('public_id', $payload['address_id'])->first();
        $branch = Branch::where('public_id', $payload['branch_id'])->first();

        if ($address === null || $branch === null) {
            return 0;
        }

        try {
            return app(CartValidator::class)
                ->validate($branch, $payload['lines'], (float) $address->lat, (float) $address->lng)['total_centimes'];
        } catch (\Throwable) {
            // A payload the test expects to be refused for another reason.
            return 0;
        }
    }

    private function place(string $key, array $overrides = [], ?string $token = null)
    {
        return $this->postJson(
            '/api/v1/customer/orders',
            $this->orderPayload($overrides),
            $this->headers($token, $key),
        );
    }

    // --- Cart validation ---------------------------------------------------------

    #[Test]
    public function a_guest_can_price_a_cart_before_signing_in(): void
    {
        $response = $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lat' => self::HOME[0],
            'lng' => self::HOME[1],
            'lines' => $this->cart(2, [$this->cheese->public_id]),
        ])->assertOk();

        // Priced from the database: (850000 + 100000) x 2.
        $this->assertSame(1900000, $response->json('data.subtotal_centimes'));
        $this->assertTrue($response->json('data.orderable'));

        // And it says out loud that it is only advice.
        $this->assertTrue($response->json('meta.advisory'));
        $this->assertSame('h3_grid_rings_demo_placeholder', $response->json('data.delivery_fee_basis'));
    }

    #[Test]
    public function the_cart_endpoint_ignores_totals_the_client_sends(): void
    {
        $response = $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lat' => self::HOME[0],
            'lng' => self::HOME[1],
            'lines' => $this->cart(),
            // A client claiming the item costs almost nothing.
            'client_subtotal_centimes' => 1,
            'subtotal_centimes' => 1,
            'total_centimes' => 1,
            'delivery_fee_centimes' => 0,
        ])->assertOk();

        $this->assertSame(850000, $response->json('data.subtotal_centimes'));
        $this->assertGreaterThan(0, $response->json('data.delivery_fee_centimes'));

        // The disagreement is reported rather than absorbed.
        $this->assertFalse($response->json('data.orderable'));
        $this->assertSame('price_changed', $response->json('data.changes.0.type'));
    }

    #[Test]
    public function pricing_a_cart_for_an_address_out_of_reach_is_refused_by_name(): void
    {
        $zone = DeliveryZone::create(['name' => 'Gombe only', 'active' => true]);
        DeliveryZoneCell::create([
            'delivery_zone_id' => $zone->id,
            'h3_cell' => app(H3Index::class)
                ->latLngToCell(self::HOME[0], self::HOME[1], (int) config('dispatch.h3.resolution')),
        ]);
        $this->branch->forceFill(['delivery_zone_id' => $zone->id])->save();

        $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lat' => self::FAR_AWAY[0],
            'lng' => self::FAR_AWAY[1],
            'lines' => $this->cart(),
        ])->assertStatus(409)->assertJsonPath('error.code', 'OUTSIDE_DELIVERY_AREA');
    }

    #[Test]
    public function a_signed_in_customer_can_price_against_their_saved_address(): void
    {
        /*
         * The bug this covers: cart pricing is a public route, so nothing
         * resolved the guard - and a perfectly good bearer token looked like
         * no token at all. A signed-in customer asking to price against their
         * own saved address was told to sign in.
         */
        $response = $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ], $this->headers())->assertOk();

        $this->assertSame(850000, $response->json('data.subtotal_centimes'));
    }

    #[Test]
    public function pricing_against_an_address_still_needs_an_account(): void
    {
        // A guest naming an address id has no addresses to name.
        $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ])->assertStatus(401);
    }

    #[Test]
    public function another_customer_cannot_price_against_someone_elses_address(): void
    {
        [, $otherToken] = $this->register('+243850000002', 'b@example.test');

        // Indistinguishable from an address that does not exist.
        $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ], $this->headers($otherToken))->assertStatus(404);
    }

    #[Test]
    public function a_cart_must_have_a_branch_and_at_least_one_line(): void
    {
        $this->postJson('/api/v1/customer/cart/validate', [
            'lat' => self::HOME[0], 'lng' => self::HOME[1], 'lines' => [],
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    // --- Placing an order --------------------------------------------------------

    #[Test]
    public function placing_an_order_returns_the_server_priced_receipt(): void
    {
        $response = $this->place('key-1', ['lines' => $this->cart(2, [$this->cheese->public_id])])
            ->assertCreated();

        $this->assertSame(1900000, $response->json('data.totals.subtotal_centimes'));
        $this->assertSame('placed', $response->json('data.status'));
        $this->assertSame('Burger Lab', $response->json('data.restaurant'));
        $this->assertSame('Lab Classic', $response->json('data.items.0.name'));
        $this->assertSame('Extra cheese', $response->json('data.items.0.modifiers.0.name'));
        $this->assertSame('h3_grid_rings_demo_placeholder', $response->json('data.totals.delivery_fee_basis'));
        // The menu's ids, so Reorder can fill the bag again (TL-060).
        $this->assertSame($this->cheese->public_id, $response->json('data.items.0.modifiers.0.id'));
        $this->assertSame($this->burger->public_id, $response->json('data.items.0.item_id'));
        $this->assertNull($response->json('data.items.0.combo_id'));
    }

    #[Test]
    public function an_order_may_not_be_placed_without_an_idempotency_key(): void
    {
        $response = $this->postJson('/api/v1/customer/orders', $this->orderPayload(), $this->headers())
            ->assertStatus(422);

        $this->assertSame('VALIDATION_FAILED', $response->json('error.code'));
        $this->assertArrayHasKey('Idempotency-Key', $response->json('error.details'));
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function the_same_key_and_the_same_payload_replay_the_first_order(): void
    {
        $first = $this->place('double-tap')->assertCreated();
        $second = $this->place('double-tap')->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame($first->json('data.reference'), $second->json('data.reference'));
        $this->assertSame('true', $second->headers->get('Idempotent-Replay'));
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function an_order_is_not_placed_at_a_total_the_customer_was_not_shown(): void
    {
        $shown = $this->orderPayload()['client_total_centimes'];

        // The delivery fee (or anything else) moved after the quote: the
        // order waits for the customer to look again (audit G-155).
        $this->place('moved', ['client_total_centimes' => $shown - 100])
            ->assertStatus(409)
            ->assertJsonPath('error.details.changes.0.type', 'price_changed');

        $this->assertSame(0, Order::count());

        $this->place('ok', ['client_total_centimes' => $shown])->assertCreated();
    }

    #[Test]
    public function an_order_without_the_confirmed_total_is_refused(): void
    {
        $payload = $this->orderPayload();
        unset($payload['client_total_centimes']);

        $this->postJson('/api/v1/customer/orders', $payload, $this->headers(key: 'no-total'))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['client_total_centimes']]]);
    }

    #[Test]
    public function a_reordered_but_identical_payload_is_still_the_same_request(): void
    {
        $this->place('same')->assertCreated();

        // The same request, typed differently: keys in another order. Hashing
        // raw bytes would call this a conflict and refuse a valid retry.
        $payload = $this->orderPayload();
        $reordered = $this->postJson('/api/v1/customer/orders', [
            'client_total_centimes' => $payload['client_total_centimes'],
            'lines' => $this->cart(),
            'address_id' => $this->addressId,
            'branch_id' => $this->branch->public_id,
        ], $this->headers(key: 'same'))->assertCreated();

        $this->assertSame('true', $reordered->headers->get('Idempotent-Replay'));
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function the_same_key_with_a_different_payload_is_a_conflict_not_a_replay(): void
    {
        $first = $this->place('reused')->assertCreated();

        $conflict = $this->place('reused', ['lines' => $this->cart(3)])
            ->assertStatus(409);

        // Serving the earlier order here would silently discard what the
        // caller actually asked for this time.
        $this->assertSame('IDEMPOTENCY_KEY_REUSED', $conflict->json('error.code'));
        $this->assertNotSame($first->json('data.id'), $conflict->json('data.id'));
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function two_customers_may_use_the_same_key(): void
    {
        [, $otherToken, $otherAddress] = $this->register('+243850000002', 'b@example.test');

        $mine = $this->place('shared')->assertCreated();
        $theirs = $this->postJson('/api/v1/customer/orders', $this->orderPayload([
            'address_id' => $otherAddress,
        ]), $this->headers($otherToken, 'shared'))->assertCreated();

        $this->assertNotSame($mine->json('data.id'), $theirs->json('data.id'));
        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function a_retry_does_not_write_a_second_history_event_or_spend_points_twice(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => $this->burger->id,
            'availability' => Availability::Available,
            'stock_count' => 10,
        ]);

        $this->place('retry', ['loyalty_points' => 200])->assertCreated();
        $this->place('retry', ['loyalty_points' => 200])->assertCreated();
        $this->place('retry', ['loyalty_points' => 200])->assertCreated();

        $order = Order::sole();
        $this->assertSame(1, $order->events()->count());
        $this->assertSame(1, LoyaltyEntry::where('reason', 'redeemed')->count());
        $this->assertSame(800, app(LoyaltyLedger::class)->balanceFor($this->customer));
    }

    #[Test]
    public function an_order_cannot_be_placed_against_someone_elses_address(): void
    {
        [, , $otherAddress] = $this->register('+243850000002', 'b@example.test');

        // Their address is indistinguishable from one that does not exist.
        $this->place('k', ['address_id' => $otherAddress])
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');

        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function placing_an_order_requires_a_token(): void
    {
        $this->postJson('/api/v1/customer/orders', $this->orderPayload(), ['Idempotency-Key' => 'k'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    // --- Refusals with names -------------------------------------------------------

    #[Test]
    public function a_closed_branch_refuses_with_its_own_code(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-29 23:30:00', 'UTC'));

        $this->place('k')->assertStatus(409)->assertJsonPath('error.code', 'BRANCH_CLOSED');
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_sold_out_item_refuses_with_its_own_code(): void
    {
        app(AvailabilityService::class)
            ->set($this->branch, $this->burger, Availability::OutOfStockUntilOpen);

        $fries = MenuItem::factory()->create([
            'menu_category_id' => $this->burger->menu_category_id,
            'name' => 'Fries', 'price_centimes' => 300000,
        ]);

        $response = $this->place('k', ['lines' => [
            ['item_id' => $this->burger->public_id, 'quantity' => 1],
            ['item_id' => $fries->public_id, 'quantity' => 1],
        ]])->assertStatus(409);

        $this->assertSame('ITEM_UNAVAILABLE', $response->json('error.code'));
        $this->assertSame('confirm_changes', $response->json('error.details.hint'));
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_price_that_moved_refuses_with_its_own_code(): void
    {
        $this->place('k', ['client_subtotal_centimes' => 10])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED');
    }

    #[Test]
    public function spending_points_you_do_not_have_refuses_with_its_own_code(): void
    {
        $response = $this->place('k', ['loyalty_points' => 5000])->assertStatus(422);

        $this->assertSame('INSUFFICIENT_LOYALTY_POINTS', $response->json('error.code'));
        $this->assertSame(0, $response->json('error.details.available_points'));
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_second_and_third_order_on_the_way_are_allowed(): void
    {
        // Several at once, like other delivery apps: a different key is a
        // different order.
        $this->place('first')->assertCreated();
        $this->place('second')->assertCreated();
        $this->place('third')->assertCreated();

        $this->assertSame(3, Order::count());
    }

    #[Test]
    public function one_more_than_the_cap_refuses_with_its_own_code_and_the_live_orders(): void
    {
        config(['orders.max_active_per_customer' => 2]);

        $first = $this->place('first')->assertCreated();
        $second = $this->place('second')->assertCreated();

        $response = $this->place('third')->assertStatus(409);

        $this->assertSame('ORDER_ALREADY_ACTIVE', $response->json('error.code'));
        // A sentence the customer can read, with the number in it.
        $this->assertStringContainsString('2', (string) $response->json('error.message'));
        // The newest live order, so the app can offer to open it, and all of them.
        $this->assertSame($second->json('data.id'), $response->json('error.details.order_id'));
        $this->assertSame(2, $response->json('error.details.limit'));
        $this->assertSame(
            [$second->json('data.id'), $first->json('data.id')],
            array_column((array) $response->json('error.details.orders'), 'id'),
        );
        $this->assertSame(2, Order::count());
    }

    #[Test]
    public function a_delivered_order_frees_a_place_under_the_cap(): void
    {
        config(['orders.max_active_per_customer' => 1]);

        $first = $this->place('first')->assertCreated();
        $this->place('second')->assertStatus(409);

        Order::where('public_id', $first->json('data.id'))->update(['status' => 'delivered']);

        $this->place('second')->assertCreated();
    }

    #[Test]
    public function a_double_tap_at_the_cap_is_still_the_same_order_not_a_refusal(): void
    {
        config(['orders.max_active_per_customer' => 1]);

        $first = $this->place('same')->assertCreated();

        // The repeated Confirm carries the same key: it is answered with the
        // order it already made, not refused for being one too many.
        $again = $this->place('same')->assertSuccessful();

        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, Order::count());
    }

    #[Test]
    public function the_price_check_says_beforehand_when_the_cap_is_reached(): void
    {
        config(['orders.max_active_per_customer' => 1]);

        $live = $this->place('first')->assertCreated();

        $response = $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ], $this->headers())->assertOk();

        // Shown with the other problems before Confirm, not after it.
        $this->assertFalse($response->json('data.orderable'));
        $this->assertNull($response->json('data.quote'));
        $change = collect((array) $response->json('data.changes'))->firstWhere('type', 'active_order_limit');
        $this->assertNotNull($change);
        $this->assertNotSame('', $change['detail']);
        $this->assertSame(1, $change['limit']);
        $this->assertSame($live->json('data.id'), $change['orders'][0]['id']);
    }

    #[Test]
    public function the_price_check_says_nothing_about_the_cap_below_it(): void
    {
        $this->place('first')->assertCreated();

        $response = $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $this->cart(),
        ], $this->headers())->assertOk();

        $this->assertTrue($response->json('data.orderable'));
        $this->assertNull(collect((array) $response->json('data.changes'))->firstWhere('type', 'active_order_limit'));
    }

    #[Test]
    public function running_out_of_stock_mid_checkout_creates_no_partial_order(): void
    {
        BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => $this->burger->id,
            'availability' => Availability::Available,
            'stock_count' => 2,
        ]);

        $response = $this->place('k', ['lines' => $this->cart(5)])->assertStatus(409);

        $this->assertSame('ITEM_UNAVAILABLE', $response->json('error.code'));
        // Named, so the app can say which line to change.
        $this->assertSame('Lab Classic', $response->json('error.details.changes.0.item'));

        $this->assertSame(0, Order::count());
        $this->assertSame(0, OrderItem::count());
        // And nothing was taken out of stock on the way through.
        $this->assertSame(2, BranchMenuItem::sole()->stock_count);
    }

    #[Test]
    public function a_successful_order_takes_its_quantity_out_of_stock(): void
    {
        BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => $this->burger->id,
            'availability' => Availability::Available,
            'stock_count' => 5,
        ]);

        $this->place('k', ['lines' => $this->cart(2)])->assertCreated();

        $this->assertSame(3, BranchMenuItem::sole()->stock_count);
    }

    // --- History, tracking, ownership ------------------------------------------------

    #[Test]
    public function the_history_is_paginated_and_only_the_customers_own(): void
    {
        $mine = $this->place('k')->assertCreated();
        Order::sole()->forceFill(['status' => 'delivered'])->save();

        [, $otherToken, $otherAddress] = $this->register('+243850000002', 'b@example.test');
        $this->postJson('/api/v1/customer/orders', $this->orderPayload([
            'address_id' => $otherAddress,
        ]), $this->headers($otherToken, 'theirs'))->assertCreated();

        $response = $this->getJson('/api/v1/customer/orders?per_page=10', $this->headers())->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame($mine->json('data.id'), $response->json('data.0.id'));
        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame(10, $response->json('meta.per_page'));
    }

    #[Test]
    public function the_active_order_is_null_when_there_is_none(): void
    {
        // Not a 404: "nothing in flight" is a normal answer.
        $this->getJson('/api/v1/customer/orders/active', $this->headers())
            ->assertOk()->assertJsonPath('data', null);
    }

    #[Test]
    public function the_active_order_is_the_one_still_on_its_way(): void
    {
        $placed = $this->place('k')->assertCreated();

        $this->getJson('/api/v1/customer/orders/active', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.id', $placed->json('data.id'))
            ->assertJsonPath('data.is_active', true);
    }

    #[Test]
    public function every_order_on_its_way_comes_back_in_full_newest_first(): void
    {
        $first = $this->place('first')->assertCreated();
        $second = $this->place('second')->assertCreated();
        Order::where('public_id', $first->json('data.id'))->update(['placed_at' => now()->subMinutes(5)]);

        $response = $this->getJson('/api/v1/customer/orders/active', $this->headers())->assertOk();

        $this->assertSame($second->json('data.id'), $response->json('data.id'));
        $this->assertSame(
            [$second->json('data.id'), $first->json('data.id')],
            array_column((array) $response->json('meta.orders'), 'id'),
        );
        // In full: what the home card shows for each.
        $this->assertSame($first->json('data.reference'), $response->json('meta.orders.1.reference'));
        $this->assertArrayHasKey('arrival', $response->json('meta.orders.1'));
        $this->assertSame($first->json('data.id'), $response->json('meta.also_active.0.id'));
    }

    #[Test]
    public function another_customers_order_is_indistinguishable_from_one_that_does_not_exist(): void
    {
        $mine = $this->place('k')->assertCreated();
        [, $otherToken] = $this->register('+243850000002', 'b@example.test');

        foreach (['', '/tracking'] as $suffix) {
            $theirs = $this->getJson(
                '/api/v1/customer/orders/'.$mine->json('data.id').$suffix,
                $this->headers($otherToken),
            )->assertStatus(404);

            $invented = $this->getJson(
                '/api/v1/customer/orders/'.Str::uuid().$suffix,
                $this->headers($otherToken),
            )->assertStatus(404);

            $this->assertSame($invented->json('error.code'), $theirs->json('error.code'));
        }
    }

    #[Test]
    public function tracking_shows_the_driver_only_while_they_are_carrying_the_order(): void
    {
        $placed = $this->place('k')->assertCreated();
        $order = Order::sole();

        $before = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id').'/tracking', $this->headers())
            ->assertOk();

        // No delivery yet: nothing to show, and no invented position.
        $this->assertNull($before->json('data.delivery'));
        $this->assertNull($before->json('data.driver'));

        $driver = Driver::factory()->readyInGombe()->create();
        $driver->user->forceFill(['name' => 'Papy Ndala'])->save();

        $delivery = Delivery::factory()->create([
            'order_id' => $order->id,
            'driver_id' => $driver->id,
            'stage' => 'toCustomer',
        ]);

        $during = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id').'/tracking', $this->headers())
            ->assertOk();

        $this->assertSame('toCustomer', $during->json('data.delivery.stage'));
        // A first name, not a surname, a photo or a phone number.
        $this->assertSame('Papy', $during->json('data.driver.first_name'));
        $this->assertNotNull($during->json('data.driver.location.lat'));
        // The vehicle in use now, to recognise it in the street (lock-screen card).
        $vehicle = $driver->vehicles()->where('active', true)->sole();
        $vehicle->forceFill(['model' => 'TVS Apache'])->save();
        $again = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id').'/tracking', $this->headers())->assertOk();
        $this->assertSame('moto', $again->json('data.driver.vehicle_type'));
        $this->assertSame('TVS Apache', $again->json('data.driver.vehicle_model'));
        $this->assertSame($vehicle->plate, $again->json('data.driver.plate'));

        $delivery->forceFill(['stage' => 'delivered', 'delivered_at' => now()])->save();

        $after = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id').'/tracking', $this->headers())
            ->assertOk();

        // The delivery is over. The customer is owed their order's progress,
        // not continued sight of where that person goes next.
        $this->assertNull($after->json('data.delivery'));
        $this->assertNull($after->json('data.driver'));
    }

    #[Test]
    public function tracking_never_carries_a_handover_code_or_a_drivers_identity(): void
    {
        $placed = $this->place('k')->assertCreated();
        $order = Order::sole();
        $driver = Driver::factory()->readyInGombe()->create();

        Delivery::factory()->create([
            'order_id' => $order->id,
            'driver_id' => $driver->id,
            'stage' => 'toCustomer',
        ]);

        $body = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id').'/tracking', $this->headers())
            ->assertOk()->getContent();

        foreach ([
            'handover', 'code_hash', 'argon', 'kyc', 'document', 'payout',
            'user_id', 'customer_id', 'driver_id', 'idempotency',
            $driver->user->email,
        ] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase(
                (string) $forbidden,
                $body,
                "Tracking leaked {$forbidden}",
            );
        }
    }

    #[Test]
    public function a_receipt_does_not_change_when_the_menu_does(): void
    {
        $placed = $this->place('k')->assertCreated();

        // The restaurant renames everything and puts the price up.
        $this->burger->forceFill(['name' => 'Lab Classic XL', 'price_centimes' => 1500000])->save();
        $this->branch->forceFill(['name' => 'Gombe Centre'])->save();
        $this->branch->restaurant->forceFill(['name' => 'Burger Laboratory'])->save();

        $response = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id'), $this->headers())
            ->assertOk();

        $this->assertSame('Lab Classic', $response->json('data.items.0.name'));
        $this->assertSame(850000, $response->json('data.items.0.unit_price_centimes'));
        $this->assertSame('Burger Lab', $response->json('data.restaurant'));
        $this->assertSame('Gombe', $response->json('data.branch'));
    }

    #[Test]
    public function a_receipt_survives_the_address_being_deleted(): void
    {
        $placed = $this->place('k', ['delivery_instructions' => 'Blue gate'])->assertCreated();

        $this->assertSame('Blue gate', $placed->json('data.address.instructions'));

        $this->deleteJson('/api/v1/customer/addresses/'.$this->addressId, [], $this->headers())
            ->assertNoContent();

        $response = $this->getJson('/api/v1/customer/orders/'.$placed->json('data.id'), $this->headers())
            ->assertOk();

        $this->assertSame('Avenue Kasa-Vubu 45, Kintambo', $response->json('data.address.address'));
        $this->assertSame('Blue gate', $response->json('data.address.instructions'));
    }

    // --- Loyalty -------------------------------------------------------------------

    #[Test]
    public function the_loyalty_balance_is_the_customers_own_and_starts_empty(): void
    {
        $this->getJson('/api/v1/customer/loyalty', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.points', 0)
            ->assertJsonPath('data.value_centimes', 0);
    }

    #[Test]
    public function the_ledger_explains_the_balance_and_shows_nobody_elses(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 500,
            'note' => 'Welcome',
        ]);

        [$other] = $this->register('+243850000002', 'b@example.test');
        LoyaltyEntry::factory()->create([
            'customer_id' => $other->id,
            'points' => 9999,
        ]);

        $response = $this->getJson('/api/v1/customer/loyalty/ledger', $this->headers())->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame(500, $response->json('data.0.points'));
        $this->assertStringNotContainsString('9999', $response->getContent());
    }

    #[Test]
    public function loyalty_requires_a_token(): void
    {
        $this->getJson('/api/v1/customer/loyalty')->assertStatus(401);
        $this->getJson('/api/v1/customer/loyalty/ledger')->assertStatus(401);
    }

    // --- Admin live tracking ---------------------------------------------------------

    #[Test]
    public function watching_drivers_live_needs_its_own_permission(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();

        $admin = User::factory()->create();
        $admin->givePermissionTo('admin.driver.view');

        // Seeing the roster is not a reason to watch someone move.
        $this->actingAs($admin)
            ->getJson('/api/v1/admin/drivers/live-locations')
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->actingAs($admin)
            ->getJson('/api/v1/admin/drivers/'.$driver->public_id.'/location')
            ->assertStatus(403);
    }

    #[Test]
    public function an_authorised_administrator_sees_positions_and_is_recorded_doing_it(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();

        $watcher = User::factory()->create();
        $watcher->givePermissionTo('drivers.live_location.view');

        $response = $this->actingAs($watcher)
            ->getJson('/api/v1/admin/drivers/live-locations')
            ->assertOk();

        $this->assertSame($driver->public_id, $response->json('data.0.driver_id'));
        $this->assertNotNull($response->json('data.0.location.lat'));
        $this->assertNotNull($response->json('data.0.location.age_seconds'));

        // Looking at where people are is itself an event worth recording.
        $this->assertSame(
            1,
            AuditLog::where('action', 'drivers.live_location.view')->where('actor_id', $watcher->id)->count(),
        );
    }

    #[Test]
    public function a_customer_token_cannot_reach_the_admin_driver_map(): void
    {
        Driver::factory()->readyInGombe()->create();

        $this->getJson('/api/v1/admin/drivers/live-locations', $this->headers())
            ->assertStatus(403);
    }

    // --- Cancelling (audit G-137) --------------------------------------------------

    #[Test]
    public function a_customer_can_cancel_before_the_restaurant_accepts(): void
    {
        $id = $this->place('cancel-1')->assertCreated()->json('data.id');

        $this->postJson("/api/v1/customer/orders/{$id}/cancel", ['reason' => 'Ordered by mistake'], $this->headers())
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        // Free to order again straight away.
        $this->place('cancel-2')->assertCreated();
    }

    #[Test]
    public function a_customer_cannot_cancel_once_the_restaurant_accepted(): void
    {
        $id = $this->place('cancel-3')->assertCreated()->json('data.id');
        Order::where('public_id', $id)->update(['status' => 'accepted']);

        $this->postJson("/api/v1/customer/orders/{$id}/cancel", [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.details.hint', 'restaurant_already_accepted');
    }

    #[Test]
    public function an_order_nobody_accepts_is_cancelled_automatically(): void
    {
        $id = $this->place('cancel-4')->assertCreated()->json('data.id');

        $this->travel((int) config('orders.accept_within_minutes') + 1)->minutes();
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();

        $this->assertSame('cancelled', Order::where('public_id', $id)->value('status')->value);
    }
}
