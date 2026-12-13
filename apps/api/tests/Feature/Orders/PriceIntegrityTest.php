<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Money\ExchangeRates;
use App\Domain\Accounts\Role;
use App\Domain\Shared\Currency;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\LoyaltyEntry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The server prices every order itself (tracker RM-22).
 *
 * Items, options, fees, tax, discount codes and points are all worked out
 * from the database. Amounts the app sends are only compared with that: a
 * tampered price is ignored where it is not an input, refused with
 * PRICE_CHANGED where it is, and money other than francs is refused by name.
 * Checkout's preview of points and codes (tracker CA-14, audit G-127) is
 * checked here too, since the payable total it shows is the one placement
 * insists on.
 */
final class PriceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Restaurant $restaurant;

    private Branch $branch;

    private MenuItem $burger;

    private MenuItemModifier $cheese;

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
        $extras = MenuItemModifierGroup::create([
            'menu_item_id' => $this->burger->id,
            'name' => 'Extras', 'min_select' => 0, 'max_select' => 1, 'required' => false,
        ]);
        $this->cheese = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $extras->id,
            'name' => 'Cheese', 'price_delta_centimes' => 150000,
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

    private function customerUser(): User
    {
        return User::query()->findOrFail($this->customer->user_id);
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(): array
    {
        return [['item_id' => $this->burger->public_id, 'quantity' => 2, 'modifier_ids' => [$this->cheese->public_id]]];
    }

    /** @param  array<string, mixed>  $extra */
    private function quote(array $extra = [], bool $signedIn = true): TestResponse
    {
        $this->forgetAuthenticatedUser();
        $request = $signedIn ? $this->actingAs($this->customerUser()) : $this;
        $where = $signedIn ? ['address_id' => $this->address->public_id] : ['lat' => self::HOME[0], 'lng' => self::HOME[1]];

        return $request->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'lines' => $this->lines(),
        ] + $where + $extra)->assertOk();
    }

    /** @param  array<string, mixed>  $body */
    private function place(array $body): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', $body + [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(),
            ]);
    }

    #[Test]
    public function prices_the_app_sends_for_items_options_fees_and_discounts_are_ignored(): void
    {
        $quote = $this->quote()->json('data');
        // Two burgers at 8,500 FC with cheese at 1,500 FC each.
        $this->assertSame(2 * (850000 + 150000), $quote['subtotal_centimes']);

        // Every amount a tampered app might add is dropped: only the total it
        // was shown is compared, and that one is honest here.
        $this->place([
            'lines' => [[
                'item_id' => $this->burger->public_id, 'quantity' => 2, 'modifier_ids' => [$this->cheese->public_id],
                'price_centimes' => 1, 'unit_price_centimes' => 1, 'line_total_centimes' => 2,
                'modifiers' => [['id' => $this->cheese->public_id, 'price_delta_centimes' => 0]],
            ]],
            'subtotal_centimes' => 2, 'delivery_fee_centimes' => 0, 'service_fee_centimes' => 0,
            'tax_centimes' => 0, 'discount_centimes' => 9999999, 'total_centimes' => 2,
            'quote_id' => $quote['quote']['id'],
            'client_total_centimes' => $quote['total_centimes'],
            'client_payable_centimes' => $quote['payable_total_centimes'],
        ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame($quote['subtotal_centimes'], (int) $order->subtotal_centimes);
        $this->assertSame($quote['delivery_fee_centimes'], (int) $order->delivery_fee_centimes);
        $this->assertSame($quote['total_centimes'], (int) $order->total_centimes);
        $this->assertSame(0, (int) $order->getAttribute('code_discount_centimes'));
    }

    #[Test]
    public function each_line_keeps_the_price_it_had_when_ordered(): void
    {
        // QA item 5: an order's lines are what the customer paid for, at
        // that moment; a later menu change does not touch them.
        $quote = $this->quote()->json('data');
        $this->place([
            'quote_id' => $quote['quote']['id'],
            'client_total_centimes' => $quote['total_centimes'],
            'client_payable_centimes' => $quote['payable_total_centimes'],
        ])->assertCreated();

        $this->burger->forceFill(['price_centimes' => 1200000])->save();
        $this->cheese->forceFill(['price_delta_centimes' => 300000])->save();

        $order = Order::query()->sole();
        $line = $order->items()->sole();
        $this->assertSame(850000 + 150000, (int) $line->unit_price_centimes);
        $this->assertSame(2 * (850000 + 150000), (int) $line->line_total_centimes);
        $this->assertSame(150000, (int) $line->modifiers()->sole()->price_delta_centimes);
        $this->assertSame((int) $order->items()->sum('line_total_centimes'), (int) $order->subtotal_centimes);
    }

    #[Test]
    public function a_tampered_total_without_a_quote_is_refused_and_nothing_is_ordered(): void
    {
        $quote = $this->quote()->json('data');

        $this->place(['client_total_centimes' => $quote['total_centimes'] - 100000])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED');

        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function a_tampered_total_against_a_locked_quote_is_refused_with_the_real_one(): void
    {
        $quote = $this->quote()->json('data');

        $this->place([
            'quote_id' => $quote['quote']['id'],
            'client_total_centimes' => 100,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED')
            ->assertJsonPath('error.details.total_centimes', $quote['total_centimes']);

        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function a_tampered_amount_to_pay_is_refused_and_the_real_one_is_accepted(): void
    {
        app(LoyaltyLedger::class)->adjust($this->customer, 5000, User::factory()->admin()->create(), 'test');
        $quote = $this->quote(['loyalty_points' => 3000])->json('data');
        // 3,000 points are 3,000 FC off.
        $this->assertSame($quote['total_centimes'] - 300000, $quote['payable_total_centimes']);

        $body = [
            'quote_id' => $quote['quote']['id'],
            'client_total_centimes' => $quote['total_centimes'],
            'loyalty_points' => 3000,
        ];

        // An app claiming more points off than the server gives.
        $this->place($body + ['client_payable_centimes' => $quote['payable_total_centimes'] - 200000])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED')
            ->assertJsonPath('error.details.hint', 'confirm_changes')
            ->assertJsonPath('error.details.payable_centimes', $quote['payable_total_centimes']);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5000, app(LoyaltyLedger::class)->balanceFor($this->customer));

        $this->place($body + ['client_payable_centimes' => $quote['payable_total_centimes']])->assertCreated();
        $order = Order::query()->sole();
        $this->assertSame($quote['payable_total_centimes'], (int) $order->total_centimes);
        $this->assertSame(2000, app(LoyaltyLedger::class)->balanceFor($this->customer));
    }

    #[Test]
    public function an_order_in_another_currency_is_refused_by_name(): void
    {
        $this->restaurant->forceFill(['currency' => 'USD'])->save();
        $this->branch->forceFill(['currency' => 'USD'])->save();
        $this->burger->forceFill(['price_centimes' => 800])->save();
        $this->cheese->forceFill(['price_delta_centimes' => 100])->save();
        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2500', CarbonImmutable::now()->subDay(), User::factory()->admin()->create());

        // The basket still prices, so the customer can see the menu, but it
        // says why it cannot be ordered.
        $cart = $this->quote()->json('data');
        $this->assertSame('USD', $cart['currency']);
        $this->assertContains('currency_not_accepted', array_column($cart['changes'], 'type'));

        $this->withHeader('Accept-Language', 'fr');
        $this->place(['client_total_centimes' => $cart['total_centimes']])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CURRENCY_NOT_ACCEPTED')
            ->assertJsonPath('error.details.currency', 'USD')
            ->assertJsonPath('error.details.accepted', ['CDF'])
            ->assertJsonPath('error.message', "Pour le moment, TastyLife n'accepte les commandes qu'en francs congolais.");

        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function checkout_shows_the_points_balance_and_what_they_take_off(): void
    {
        app(LoyaltyLedger::class)->adjust($this->customer, 2500, User::factory()->admin()->create(), 'test');

        $loyalty = $this->quote()->json('data.loyalty');
        $this->assertSame(2500, $loyalty['balance']);
        $this->assertSame(250000, $loyalty['value_centimes']);
        $this->assertSame(0, $loyalty['discount_centimes']);

        $data = $this->quote(['loyalty_points' => 2500])->json('data');
        $this->assertTrue($data['loyalty']['valid']);
        $this->assertSame(2500, $data['loyalty']['points_applied']);
        $this->assertSame(250000, $data['loyalty']['discount_centimes']);
        $this->assertSame($data['total_centimes'] - 250000, $data['payable_total_centimes']);
    }

    #[Test]
    public function more_points_than_the_customer_holds_are_reported_not_applied(): void
    {
        app(LoyaltyLedger::class)->adjust($this->customer, 100, User::factory()->admin()->create(), 'test');

        $data = $this->withHeader('Accept-Language', 'fr')->quote(['loyalty_points' => 5000])->json('data');
        $this->assertFalse($data['loyalty']['valid']);
        $this->assertSame('insufficient_points', $data['loyalty']['reason']);
        $this->assertSame(0, $data['loyalty']['discount_centimes']);
        $this->assertSame($data['total_centimes'], $data['payable_total_centimes']);
        $this->assertNotEmpty($data['loyalty']['message']);

        // A guest has no points to spend.
        $guest = $this->quote(['loyalty_points' => 10], signedIn: false)->json('data.loyalty');
        $this->assertSame('sign_in_required', $guest['reason']);
        $this->assertSame('Connectez-vous pour utiliser vos points.', $guest['message']);
    }

    #[Test]
    public function points_never_take_off_more_than_the_food_left_after_a_code(): void
    {
        DiscountCode::create([
            'code' => 'HALF', 'kind' => 'percent', 'percent_bps' => 5000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
        app(LoyaltyLedger::class)->adjust($this->customer, 50000, User::factory()->admin()->create(), 'test');

        $data = $this->quote(['loyalty_points' => 50000, 'discount_code' => 'half'])->json('data');
        $food = 2 * (850000 + 150000);
        $this->assertTrue($data['discount']['valid']);
        $this->assertSame($food / 2, $data['discount']['amount_minor']);
        // Only the points the other half of the food needs are used.
        $this->assertSame($food / 2, $data['loyalty']['discount_centimes']);
        $this->assertSame(($food / 2) / 100, $data['loyalty']['points_applied']);
        $this->assertSame($data['total_centimes'] - $food, $data['payable_total_centimes']);

        $this->place([
            'quote_id' => $data['quote']['id'],
            'client_total_centimes' => $data['total_centimes'],
            'client_payable_centimes' => $data['payable_total_centimes'],
            'loyalty_points' => 50000,
            'discount_code' => 'half',
        ])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame($data['payable_total_centimes'], (int) $order->total_centimes);
        $this->assertSame(-($food / 2) / 100, (int) LoyaltyEntry::query()->where('order_id', $order->id)->sum('points'));
    }

    #[Test]
    public function a_refused_discount_code_says_why_in_the_customers_language(): void
    {
        $data = $this->withHeader('Accept-Language', 'fr')->quote(['discount_code' => 'nope'])->json('data');

        $this->assertFalse($data['discount']['valid']);
        $this->assertSame('unknown', $data['discount']['reason']);
        $this->assertSame('Ce code de réduction n’existe pas.', $data['discount']['message']);
        $this->assertSame($data['total_centimes'], $data['payable_total_centimes']);
    }
}
