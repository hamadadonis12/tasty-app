<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\CartValidator;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Customers\OrderPlacement;
use App\Application\Customers\ServiceabilityService;
use App\Application\Money\ExchangeRates;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderQuote;
use App\Models\Restaurant;
use App\Models\TaxRate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fee rules and tax (audit G-115), locked quotes (audit G-119), pickup
 * (audit G-131) and the smaller ordering fixes (audit G-174).
 */
final class PricingAndQuotesTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Restaurant $restaurant;

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $this->restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Gombe']);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id]);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Lab Classic',
            'price_centimes' => 850000,
        ]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(int $quantity = 1): array
    {
        return [['item_id' => $this->burger->public_id, 'quantity' => $quantity]];
    }

    private function cart(int $quantity = 1, string $fulfilment = CartValidator::DELIVERY): array
    {
        return app(CartValidator::class)->validate(
            $this->branch->fresh(['restaurant']),
            $this->lines($quantity),
            ...($fulfilment === CartValidator::PICKUP ? [null, null] : self::HOME),
            fulfilment: $fulfilment,
        );
    }

    private function customerUser(): User
    {
        return User::query()->findOrFail($this->customer->user_id);
    }

    // --- G-115: nothing configured, nothing changes -------------------------

    #[Test]
    public function with_no_rule_and_no_rate_the_bill_is_exactly_what_it_was(): void
    {
        $result = $this->cart(2);

        // The fee from config/orders.php, as before: base + rings x rate.
        $expectedFee = min(
            (int) config('orders.delivery_fee_base_centimes')
                + app(H3Index::class)->gridDistance(
                    $this->branch->h3_cell,
                    app(ServiceabilityService::class)->cellFor(...self::HOME),
                ) * (int) config('orders.delivery_fee_per_ring_centimes'),
            (int) config('orders.delivery_fee_max_centimes'),
        );

        $this->assertSame(1700000, $result['subtotal_centimes']);
        $this->assertSame($expectedFee, $result['delivery_fee_centimes']);
        $this->assertSame(0, $result['small_order_fee_centimes']);
        $this->assertSame(0, $result['tax_centimes']);
        $this->assertSame(1700000 + $expectedFee, $result['total_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(2), (string) Str::uuid());

        $this->assertSame(1700000 + $expectedFee, $order->total_centimes);
        $this->assertSame(0, (int) $order->getAttribute('tax_centimes'));
        $this->assertSame(0, (int) $order->getAttribute('small_order_fee_centimes'));
    }

    // --- G-115: rules ---------------------------------------------------------

    #[Test]
    public function a_default_rule_prices_by_base_and_rings_with_a_small_order_fee_and_a_minimum(): void
    {
        DeliveryFeeRule::create([
            'name' => 'Kinshasa',
            'base_fee_centimes' => 100000,
            'per_ring_centimes' => 0,
            'minimum_order_centimes' => 500000,
            'small_order_threshold_centimes' => 2000000,
            'small_order_fee_centimes' => 50000,
        ]);

        $small = $this->cart(1);
        $this->assertSame(100000, $small['delivery_fee_centimes']);
        $this->assertSame(50000, $small['small_order_fee_centimes']);
        $this->assertSame(850000 + 100000 + 50000, $small['total_centimes']);
        $this->assertTrue($small['orderable']);

        $large = $this->cart(3);
        $this->assertSame(0, $large['small_order_fee_centimes']);

        // Below the minimum: shown, and not orderable.
        $this->burger->forceFill(['price_centimes' => 100000])->save();
        $tiny = $this->cart(1);
        $this->assertFalse($tiny['orderable']);
        $this->assertSame('below_minimum', $tiny['changes'][0]['type']);
    }

    #[Test]
    public function a_zone_rule_wins_over_the_default_and_distance_bands_replace_the_per_ring_price(): void
    {
        $zone = DeliveryZone::query()->create(['name' => 'Gombe', 'active' => true]);
        $this->branch->forceFill(['delivery_zone_id' => $zone->id])->save();
        $zone->cells()->create(['h3_cell' => app(ServiceabilityService::class)->cellFor(...self::HOME)]);

        DeliveryFeeRule::create(['name' => 'Default', 'base_fee_centimes' => 900000, 'per_ring_centimes' => 0]);
        DeliveryFeeRule::create([
            'name' => 'Gombe bands',
            'delivery_zone_id' => $zone->id,
            'base_fee_centimes' => 0,
            'per_ring_centimes' => 0,
            'distance_bands' => [['up_to_rings' => 2, 'fee_centimes' => 30000], ['up_to_rings' => 50, 'fee_centimes' => 70000]],
        ]);

        $fee = $this->cart()['delivery_fee_centimes'];

        $this->assertContains($fee, [30000, 70000]);
    }

    #[Test]
    public function a_pickup_has_no_delivery_fee_and_needs_no_address(): void
    {
        DeliveryFeeRule::create(['name' => 'Default', 'base_fee_centimes' => 100000, 'per_ring_centimes' => 0,
            'small_order_threshold_centimes' => 9000000, 'small_order_fee_centimes' => 50000]);

        $result = $this->cart(1, CartValidator::PICKUP);

        $this->assertSame(0, $result['delivery_fee_centimes']);
        $this->assertSame(0, $result['small_order_fee_centimes']);
        $this->assertSame(850000, $result['total_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, null, $this->lines(), (string) Str::uuid(), fulfilment: CartValidator::PICKUP);

        $this->assertTrue($order->isPickup());
        $this->assertNull($order->getAttribute('address_snapshot'));
        $this->assertSame([], $order->allowed_vehicle_types);
    }

    // --- G-115: tax ------------------------------------------------------------

    #[Test]
    public function exclusive_vat_is_added_and_kept_on_the_order(): void
    {
        TaxRate::create(['country_code' => 'CD', 'label' => 'TVA', 'rate_basis_points' => 1600]);
        config(['orders.delivery_fee_base_centimes' => 0, 'orders.delivery_fee_per_ring_centimes' => 0]);

        $result = $this->cart(1);

        $this->assertSame(136000, $result['tax_centimes']);
        $this->assertSame(850000 + 136000, $result['total_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), (string) Str::uuid());

        $this->assertSame(136000, (int) $order->getAttribute('tax_centimes'));
        $this->assertSame(1600, (int) $order->getAttribute('tax_rate_basis_points'));
        $this->assertSame('TVA', $order->getAttribute('tax_label'));
    }

    #[Test]
    public function inclusive_vat_is_shown_but_not_added_and_a_city_rate_beats_the_country_rate(): void
    {
        // In Kinshasa, the platform's default city (audit G-117).
        $this->branch->forceFill(['city_id' => app(CityDirectory::class)->defaultId()])->save();
        TaxRate::create(['country_code' => 'CD', 'label' => 'TVA', 'rate_basis_points' => 1600]);
        TaxRate::create(['country_code' => 'CD', 'city' => 'kinshasa', 'label' => 'TVA Kin', 'rate_basis_points' => 1000, 'inclusive' => true]);
        config(['orders.delivery_fee_base_centimes' => 0, 'orders.delivery_fee_per_ring_centimes' => 0]);

        $result = $this->cart(1);

        // 10% inside 8,500 FC is 772.73 FC.
        $this->assertSame(77273, $result['tax_centimes']);
        $this->assertTrue($result['tax']['inclusive']);
        $this->assertSame('TVA Kin', $result['tax']['label']);
        $this->assertSame(850000, $result['total_centimes']);
    }

    #[Test]
    public function a_franc_fee_rule_is_converted_for_a_dollar_order_or_refused_without_a_rate(): void
    {
        // A dollar restaurant (audit G-40): its menu is priced in US cents.
        $this->restaurant->forceFill(['currency' => 'USD'])->save();
        $this->branch->forceFill(['currency' => 'USD'])->save();
        $this->burger->forceFill(['price_centimes' => 800])->save();

        // Every amount on the rule is in francs.
        DeliveryFeeRule::create([
            'name' => 'Kinshasa', 'currency' => 'CDF',
            'base_fee_centimes' => 250000, 'per_ring_centimes' => 0,
            'minimum_order_centimes' => 1250000,
            'small_order_threshold_centimes' => 2500000, 'small_order_fee_centimes' => 100000,
        ]);
        TaxRate::create(['country_code' => 'CD', 'label' => 'TVA', 'rate_basis_points' => 1600]);

        // No rate: refused, never priced as if francs were dollars.
        try {
            $this->cart();
            $this->fail('Priced a dollar order with franc fees and no exchange rate.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::ExchangeRateMissing, $e->errorCode);
        }

        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2500', CarbonImmutable::now()->subDay(), User::factory()->admin()->create());
        $result = $this->cart();

        $this->assertSame('USD', $result['currency']);
        $this->assertSame(800, $result['subtotal_centimes']);
        // 2,500 FC at 2,500 FC to the dollar: $1.00.
        $this->assertSame(100, $result['delivery_fee_centimes']);
        // The threshold is 25,000 FC = $10: an $8 order pays the 1,000 FC = $0.40 fee.
        $this->assertSame(40, $result['small_order_fee_centimes']);
        // The 12,500 FC minimum is $5: an $8 order is above it.
        $this->assertSame(500, $result['minimum_order_centimes']);
        $this->assertSame([], array_values(array_filter($result['changes'], fn (array $c): bool => $c['type'] === 'below_minimum')));
        // 16% on the $8 of food, in dollars, added on top.
        $this->assertSame(128, $result['tax_centimes']);
        $this->assertSame(800 + 100 + 40 + 128, $result['total_centimes']);
    }

    // --- G-115: the console ------------------------------------------------------

    #[Test]
    public function administrators_set_rules_and_rates_and_every_change_is_audited(): void
    {
        $admin = User::factory()->admin()->create();

        $rule = $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/fee-rules', [
                'name' => 'Default',
                'base_fee_centimes' => 120000,
                'per_ring_centimes' => 30000,
            ])->assertCreated()->json('data.id');

        $this->actingAs($admin)->patchJson("/api/v1/admin/pricing/fee-rules/{$rule}", ['base_fee_centimes' => 150000])
            ->assertOk()->assertJsonPath('data.base_fee_centimes', 150000);

        // A second active default is refused with a reason, not a 500.
        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/fee-rules', ['name' => 'Another', 'base_fee_centimes' => 1, 'per_ring_centimes' => 1])
            ->assertStatus(422);

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/tax-rates', ['country_code' => 'cd', 'label' => 'TVA', 'rate_basis_points' => 1600])
            ->assertCreated()->assertJsonPath('data.country_code', 'CD');

        $this->actingAs($admin)->getJson('/api/v1/admin/pricing')
            ->assertOk()->assertJsonCount(1, 'data.fee_rules')->assertJsonCount(1, 'data.tax_rates');

        $updated = AuditLog::query()->where('action', 'pricing.fee_rule.updated')->sole();
        $this->assertSame(120000, $updated->before['base_fee_centimes']);
        $this->assertSame(150000, $updated->after['base_fee_centimes']);
        $this->assertTrue(AuditLog::query()->where('action', 'pricing.tax_rate.created')->exists());

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->getJson('/api/v1/admin/pricing')->assertForbidden();
    }

    // --- G-119: locked quotes --------------------------------------------------

    private function quoteOverHttp(): array
    {
        return $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => $this->lines(),
        ])->assertOk()->json('data');
    }

    private function placeOverHttp(array $quote, ?int $total = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(),
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $total ?? $quote['total_centimes'],
            ]);
    }

    #[Test]
    public function a_discount_code_is_taken_off_a_locked_quote(): void
    {
        // Discount codes (audit G-127) on top of the locked fees (G-119).
        DiscountCode::create([
            'code' => 'WELCOME10', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
        $quote = $this->quoteOverHttp();

        // A rule raised after the quote does not reach this order.
        DeliveryFeeRule::create(['name' => 'Pricier', 'base_fee_centimes' => 999000, 'per_ring_centimes' => 0]);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(),
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
                'discount_code' => 'WELCOME10',
            ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame($quote['quote']['id'], $order->getAttribute('quote_id'));
        $this->assertSame($quote['delivery_fee_centimes'], (int) $order->delivery_fee_centimes);
        // 10% of the 8,500 FC of food.
        $this->assertSame(85000, (int) $order->getAttribute('code_discount_centimes'));
        $this->assertSame($quote['total_centimes'] - 85000, (int) $order->total_centimes);
        $this->assertSame(1, DiscountRedemption::query()->count());
    }

    #[Test]
    public function the_cart_returns_a_quote_that_holds_for_the_configured_minutes(): void
    {
        $data = $this->quoteOverHttp();

        $this->assertNotNull($data['quote']);
        $this->assertSame((int) config('orders.quote_lock_minutes'), $data['quote']['locked_minutes']);
        $this->assertSame(now()->addMinutes((int) config('orders.quote_lock_minutes'))->toIso8601String(), $data['quote']['expires_at']);
    }

    #[Test]
    public function a_fee_rule_changed_after_the_quote_does_not_change_what_the_customer_pays(): void
    {
        $quote = $this->quoteOverHttp();

        DeliveryFeeRule::create(['name' => 'Pricier', 'base_fee_centimes' => 999000, 'per_ring_centimes' => 0]);
        TaxRate::create(['country_code' => 'CD', 'label' => 'TVA', 'rate_basis_points' => 1600]);

        $this->placeOverHttp($quote)->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame($quote['total_centimes'], $order->total_centimes);
        $this->assertSame(0, (int) $order->getAttribute('tax_centimes'));
        $this->assertSame($quote['quote']['id'], $order->getAttribute('quote_id'));
        $this->assertSame($order->id, OrderQuote::query()->sole()->order_id);
    }

    #[Test]
    public function a_menu_price_changed_after_the_quote_is_refused_with_a_fresh_quote(): void
    {
        $quote = $this->quoteOverHttp();

        $this->burger->forceFill(['price_centimes' => 950000])->save();

        $response = $this->placeOverHttp($quote)->assertStatus(409)
            ->assertJsonPath('error.code', ErrorCode::MenuChanged->value);

        $fresh = $response->json('error.details.quote');
        $this->assertNotNull($fresh);
        $this->assertNotSame($quote['quote']['id'], $fresh['id']);
        $this->assertSame($quote['total_centimes'] + 100000, $fresh['total_centimes']);
        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function an_expired_quote_is_refused_and_a_used_one_cannot_be_used_twice(): void
    {
        $quote = $this->quoteOverHttp();

        Carbon::setTestNow(now()->addMinutes((int) config('orders.quote_lock_minutes') + 1));

        $this->placeOverHttp($quote)->assertStatus(409)
            ->assertJsonPath('error.code', ErrorCode::QuoteExpired->value)
            ->assertJsonPath('error.details.hint', 'quote_expired');

        $fresh = $this->quoteOverHttp();
        $this->placeOverHttp($fresh)->assertCreated();

        // Cancel so the one-active-order rule does not answer first.
        Order::query()->update(['status' => OrderStatus::Cancelled->value]);

        $this->placeOverHttp($fresh)->assertStatus(409)
            ->assertJsonPath('error.code', ErrorCode::QuoteExpired->value)
            ->assertJsonPath('error.details.hint', 'quote_used');
    }

    #[Test]
    public function a_quote_for_another_basket_is_refused(): void
    {
        $quote = $this->quoteOverHttp();
        $this->forgetAuthenticatedUser();

        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(3),
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
            ])->assertStatus(422)->assertJsonValidationErrors(['quote_id'], 'error.details');
    }

    // --- G-174: the smaller ordering fixes ----------------------------------

    #[Test]
    public function two_lines_of_the_same_item_are_checked_against_stock_together(): void
    {
        BranchMenuItem::query()->updateOrCreate(
            ['branch_id' => $this->branch->id, 'menu_item_id' => $this->burger->id],
            ['availability' => 'available', 'stock_count' => 3],
        );

        $result = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [
            ['item_id' => $this->burger->public_id, 'quantity' => 2],
            ['item_id' => $this->burger->public_id, 'quantity' => 2, 'notes' => 'no onions'],
        ], ...self::HOME);

        $this->assertFalse($result['orderable']);
        $this->assertSame('quantity_reduced', $result['changes'][0]['type']);
        $this->assertSame(1, $result['changes'][0]['available']);
        $this->assertSame(3, array_sum(array_column($result['lines'], 'quantity')));
    }

    #[Test]
    public function points_are_earned_on_the_food_not_on_the_delivery_fee(): void
    {
        config(['orders.delivery_fee_base_centimes' => 5000000]);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), (string) Str::uuid());
        $order->forceFill(['status' => OrderStatus::Delivered])->save();

        $entry = app(LoyaltyLedger::class)->earnForDelivered($order);

        // 8,500 FC of food is 85 points; the 50,000 FC fee earns nothing.
        $this->assertSame(85, $entry?->points);
    }

    #[Test]
    public function checkout_instructions_stay_on_the_order_and_do_not_overwrite_the_saved_address(): void
    {
        $this->address->forceFill(['instructions' => 'Blue gate'])->save();

        $order = app(OrderPlacement::class)->place(
            $this->customer, $this->branch, $this->address, $this->lines(), (string) Str::uuid(),
            deliveryInstructions: 'Leave it with the guard tonight',
        );

        $this->assertSame('Leave it with the guard tonight', $order->address_snapshot['instructions']);
        $this->assertSame('Blue gate', $this->address->fresh()?->getAttribute('instructions'));
    }

    #[Test]
    public function the_idempotency_window_setting_is_honoured(): void
    {
        $key = (string) Str::uuid();
        $first = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), $key);

        Carbon::setTestNow(now()->addMinutes((int) config('orders.idempotency_window_minutes') - 1));
        $this->assertSame($first->id, app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), $key)->id);

        Carbon::setTestNow(now()->addMinutes(5));

        try {
            app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), $key);
            $this->fail('A key reused after the window must not return last week\'s order as if new.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::IdempotencyKeyReused, $e->errorCode);
        }
    }

    #[Test]
    public function a_suspended_restaurant_is_reported_as_suspended_not_as_out_of_area(): void
    {
        $this->restaurant->forceFill(['status' => 'suspended', 'status_reason' => 'Hygiene'])->save();

        try {
            $this->cart();
            $this->fail('Expected a refusal.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::RestaurantSuspended, $e->errorCode);
        }
    }
}
