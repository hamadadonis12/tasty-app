<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Cities\CityDemand;
use App\Application\Cities\CityDirectory;
use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Application\Dispatch\DispatchPressure;
use App\Application\Dispatch\DispatchService;
use App\Application\Earnings\EarningsLedger;
use App\Domain\Accounts\Role;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BusyFeeRule;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryFeeRule;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The busy-time delivery fee (tracker G-124, #59): fixed peak periods and a
 * demand trigger, shown as its own line, held by the locked quote, and
 * shared with the driver.
 */
final class BusyTimePricingTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    private int $cityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 3 December 2026, 10:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $this->cityId = app(CityDirectory::class)->defaultId();
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe', 'city_id' => $this->cityId]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);

        // A flat 2,000 FC delivery fee, so every surcharge is easy to read.
        DeliveryFeeRule::create(['name' => 'Flat', 'base_fee_centimes' => 200000, 'per_ring_centimes' => 0]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<int, array<string, mixed>> */
    private function lines(): array
    {
        return [['item_id' => $this->burger->public_id, 'quantity' => 1]];
    }

    private function cart(string $fulfilment = CartValidator::DELIVERY): array
    {
        return app(CartValidator::class)->validate(
            $this->branch->fresh(['restaurant']),
            $this->lines(),
            ...($fulfilment === CartValidator::PICKUP ? [null, null] : self::HOME),
            fulfilment: $fulfilment,
        );
    }

    /** @param  array<string, mixed>  $overrides */
    private function lunchRule(array $overrides = []): BusyFeeRule
    {
        return BusyFeeRule::create($overrides + [
            'name' => 'Weekday lunch',
            'city_id' => $this->cityId,
            'days' => [0, 1, 2, 3, 4],
            'starts_at' => '09:30',
            'ends_at' => '11:00',
            'surcharge_type' => BusyFeeRule::PERCENT,
            'surcharge_value' => 2500,
            'max_surcharge_centimes' => 100000,
            'driver_share_basis_points' => 5000,
        ]);
    }

    #[Test]
    public function with_no_rule_nothing_changes(): void
    {
        $result = $this->cart();

        $this->assertSame(0, $result['busy_fee_centimes']);
        $this->assertSame(850000 + 200000, $result['total_centimes']);
    }

    #[Test]
    public function a_peak_period_adds_its_own_line_in_the_citys_time_and_not_outside_it(): void
    {
        $this->lunchRule();

        $result = $this->cart();
        // 25% of 2,000 FC.
        $this->assertSame(50000, $result['busy_fee_centimes']);
        $this->assertSame(25000, $result['busy_fee_driver_share_centimes']);
        $this->assertSame('schedule', $result['busy_fee_reason']);
        $this->assertSame(200000, $result['delivery_fee_centimes']);
        $this->assertSame(850000 + 200000 + 50000, $result['total_centimes']);

        // 11:00 in Kinshasa is the end of the window.
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);

        // Saturday is not in the rule.
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00', 'UTC'));
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);
    }

    #[Test]
    public function a_window_past_midnight_belongs_to_the_evening_it_started(): void
    {
        $this->lunchRule(['name' => 'Friday night', 'days' => [4], 'starts_at' => '22:00', 'ends_at' => '02:00']);

        // Saturday 01:00 in Kinshasa: still Friday night.
        Carbon::setTestNow(Carbon::parse('2026-12-05 00:00:00', 'UTC'));
        $this->assertSame(50000, $this->cart()['busy_fee_centimes']);

        // Sunday 01:00: Saturday night is not in the rule.
        Carbon::setTestNow(Carbon::parse('2026-12-06 00:00:00', 'UTC'));
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);
    }

    #[Test]
    public function demand_applies_when_too_few_drivers_for_the_waiting_orders_and_an_old_reading_does_not_count(): void
    {
        BusyFeeRule::create([
            'name' => 'Rush', 'city_id' => $this->cityId,
            'demand_ratio_basis_points' => 15000, 'demand_min_waiting' => 3,
            'surcharge_type' => BusyFeeRule::FIXED, 'surcharge_value' => 30000,
        ]);

        // No reading at all: not busy.
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);

        // 6 waiting for 5 drivers is 1.2 per driver: below 1.5.
        app(CityDemand::class)->record($this->cityId, 6, 5);
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);

        app(CityDemand::class)->record($this->cityId, 6, 4);
        $result = $this->cart();
        $this->assertSame(30000, $result['busy_fee_centimes']);
        $this->assertSame('demand', $result['busy_fee_reason']);

        // Two waiting and nobody online is below the minimum of three.
        app(CityDemand::class)->record($this->cityId, 2, 0);
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);

        // A reading the scheduler never refreshed stops counting.
        app(CityDemand::class)->record($this->cityId, 9, 1);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->assertSame(0, $this->cart()['busy_fee_centimes']);
    }

    #[Test]
    public function the_highest_rule_wins_rules_never_stack_and_a_pickup_pays_none(): void
    {
        $this->lunchRule();
        $this->lunchRule(['name' => 'Everywhere', 'city_id' => null, 'surcharge_type' => BusyFeeRule::FIXED,
            'surcharge_value' => 80000, 'max_surcharge_centimes' => null]);
        $this->lunchRule(['name' => 'Off', 'surcharge_type' => BusyFeeRule::FIXED, 'surcharge_value' => 999999, 'active' => false]);

        $this->assertSame(80000, $this->cart()['busy_fee_centimes']);
        $this->assertSame(0, $this->cart(CartValidator::PICKUP)['busy_fee_centimes']);
    }

    #[Test]
    public function the_cart_shows_the_line_the_quote_holds_it_and_the_driver_is_paid_a_share(): void
    {
        $rule = $this->lunchRule();

        $quote = $this->actingAs(User::query()->findOrFail($this->customer->user_id))
            ->postJson('/api/v1/customer/cart/validate', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(),
            ])->assertOk()
            ->assertJsonPath('data.busy_fee_centimes', 50000)
            ->assertJsonPath('data.busy_fee.label', 'Busy-time delivery fee')
            ->assertJsonPath('data.busy_fee.reason', 'schedule')
            ->assertJsonPath('data.fee_lines.1', ['code' => 'busy_time', 'label' => 'Busy-time delivery fee', 'amount_centimes' => 50000])
            ->json('data');

        // The rush ends before the customer confirms: they pay what they saw.
        $rule->forceFill(['active' => false])->save();

        $this->forgetAuthenticatedUser();
        $this->actingAs(User::query()->findOrFail($this->customer->user_id))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => $this->lines(),
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
            ])->assertCreated()
            ->assertJsonPath('data.totals.busy_fee_centimes', 50000);

        $order = Order::query()->sole();
        $this->assertSame(50000, (int) $order->getAttribute('busy_fee_centimes'));
        $this->assertSame(25000, (int) $order->getAttribute('busy_fee_driver_share_centimes'));
        $this->assertSame($rule->public_id, $order->getAttribute('busy_fee_rule_id'));
        $this->assertSame(850000 + 200000 + 50000, (int) $order->total_centimes);

        // The delivery pays the driver their share on top of the usual payout.
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->assertSame(25000, (int) $delivery->getAttribute('busy_bonus_centimes'));

        $driver = Driver::factory()->create();
        $delivery->forceFill(['driver_id' => $driver->id])->save();
        $earning = app(EarningsLedger::class)->recordFor($delivery->fresh());

        $this->assertNotNull($earning);
        $this->assertSame(25000, $earning->breakdown['busy_time_centimes']);
        $this->assertSame(
            (int) $delivery->payout_centimes,
            $earning->breakdown['base_centimes'] + $earning->breakdown['distance_centimes'] + $earning->breakdown['busy_time_centimes'],
        );
    }

    #[Test]
    public function an_order_placed_without_a_quote_is_priced_with_the_busy_fee_it_was_shown(): void
    {
        $this->lunchRule();

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), (string) Str::uuid());

        $this->assertSame(50000, (int) $order->getAttribute('busy_fee_centimes'));
        $this->assertSame(850000 + 200000 + 50000, (int) $order->total_centimes);
    }

    #[Test]
    public function dispatch_measures_waiting_orders_and_online_drivers_per_city(): void
    {
        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $this->lines(), (string) Str::uuid());
        app(DispatchService::class)->dispatch($order);

        $readings = app(DispatchPressure::class)->measure();

        $this->assertSame(1, $readings[$this->cityId]['waiting']);
        $this->assertSame(1, app(CityDemand::class)->latest($this->cityId)['waiting']);
    }

    #[Test]
    public function administrators_manage_rules_with_a_preview_and_every_change_is_audited(): void
    {
        $admin = User::factory()->admin()->create();
        $city = app(CityDirectory::class)->default()->getAttribute('public_id');

        // A rule with no period and no demand level is refused.
        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/busy-fee-rules', [
                'name' => 'Always', 'surcharge_type' => 'fixed', 'surcharge_value' => 10000,
            ])->assertStatus(422);

        $id = $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/busy-fee-rules', [
                'name' => 'Lunch', 'city_id' => $city, 'days' => [3, 0, 3], 'starts_at' => '09:30', 'ends_at' => '11:00',
                'surcharge_type' => 'percent', 'surcharge_value' => 2500, 'max_surcharge_centimes' => 40000,
                'driver_share_basis_points' => 5000,
            ])->assertStatus(422)->json('data.id');
        $this->assertNull($id);

        $id = $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/busy-fee-rules', [
                'name' => 'Lunch', 'city_id' => $city, 'days' => [3, 0], 'starts_at' => '09:30', 'ends_at' => '11:00',
                'surcharge_type' => 'percent', 'surcharge_value' => 2500, 'max_surcharge_centimes' => 40000,
                'driver_share_basis_points' => 5000,
            ])->assertCreated()
            ->assertJsonPath('data.days', [0, 3])
            ->assertJsonPath('data.city.name', 'Kinshasa')
            ->json('data.id');

        $this->actingAs($admin)->patchJson("/api/v1/admin/pricing/busy-fee-rules/{$id}", ['surcharge_value' => 3000])
            ->assertOk()->assertJsonPath('data.surcharge_value', 3000);

        // Removing the only trigger is refused.
        $this->actingAs($admin)->patchJson("/api/v1/admin/pricing/busy-fee-rules/{$id}", ['days' => null])
            ->assertStatus(422);

        $this->actingAs($admin)->getJson('/api/v1/admin/pricing')
            ->assertOk()->assertJsonCount(1, 'data.busy_fee_rules')
            ->assertJsonPath('data.busy_fee_rules.0.starts_at', '09:30');

        // Preview: a fee of 2,000 FC on Thursday 10:00 local, capped at 400 FC.
        $this->actingAs($admin)->postJson('/api/v1/admin/pricing/busy-fee-rules/preview', [
            'name' => 'Lunch', 'city_id' => $city, 'days' => [3], 'starts_at' => '09:30', 'ends_at' => '11:00',
            'surcharge_type' => 'percent', 'surcharge_value' => 2500, 'max_surcharge_centimes' => 40000,
            'driver_share_basis_points' => 5000, 'delivery_fee_centimes' => 200000,
        ])->assertOk()
            ->assertJsonPath('data.applies', true)
            ->assertJsonPath('data.reason', 'schedule')
            ->assertJsonPath('data.busy_fee_centimes', 40000)
            ->assertJsonPath('data.driver_share_centimes', 20000)
            ->assertJsonPath('data.customer_pays_centimes', 240000);

        // A demand to imagine.
        $this->actingAs($admin)->postJson('/api/v1/admin/pricing/busy-fee-rules/preview', [
            'name' => 'Rush', 'demand_ratio_basis_points' => 20000, 'surcharge_type' => 'fixed', 'surcharge_value' => 30000,
            'delivery_fee_centimes' => 200000, 'waiting_orders' => 10, 'online_drivers' => 4,
        ])->assertOk()->assertJsonPath('data.applies', true)->assertJsonPath('data.reason', 'demand');

        $updated = AuditLog::query()->where('action', 'pricing.busy_fee_rule.updated')->first();
        $this->assertNotNull($updated);
        $this->assertSame(2500, $updated->before['surcharge_value']);
        $this->assertSame(3000, $updated->after['surcharge_value']);

        $owner = User::factory()->owner()->create();
        $this->forgetAuthenticatedUser();
        $this->actingAs($owner)->postJson('/api/v1/admin/pricing/busy-fee-rules/preview', [])->assertForbidden();
    }
}
