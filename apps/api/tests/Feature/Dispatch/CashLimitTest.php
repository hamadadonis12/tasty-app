<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Cities\CashLimits;
use App\Application\Dispatch\DriverEligibility;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Orders\OrderPaymentMethod;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Driver cash limit (enterprise gaps B2): a driver holding more cash for
 * TastyLife than their city allows is offered no cash orders, still gets
 * prepaid ones, sees how much to hand in, and finance sees them listed.
 */
final class CashLimitTest extends TestCase
{
    use RefreshDatabase;

    private DriverEligibility $eligibility;

    private Branch $branch;

    private City $city;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['dispatch.cash_limit.limit_minor' => null, 'dispatch.cash_limit.warning_minor' => null, 'dispatch.cash_limit.warning_percent' => 80]);

        $this->eligibility = app(DriverEligibility::class);
        $this->branch = Branch::factory()->create();
        $this->city = City::where('is_default', true)->firstOrFail();
        // 100 000 FC limit, warning above 80 000 FC (in centimes).
        $this->city->forceFill(['cash_limit_minor' => 10_000_000, 'cash_warning_minor' => 8_000_000])->save();
    }

    private function driverHolding(int $minor, string $currency = 'CDF'): Driver
    {
        $driver = Driver::factory()->readyInGombe()->create()->fresh();
        $driver->forceFill(['city_id' => $this->city->id])->save();
        if ($minor > 0) {
            app(DriverCash::class)->collected((int) $driver->id, Order::factory()->create()->id, $minor, $currency);
        }

        return $driver->fresh();
    }

    private function order(OrderPaymentMethod $method): Order
    {
        return Order::factory()->ready()->create(['branch_id' => $this->branch->id, 'payment_method' => $method]);
    }

    #[Test]
    public function a_driver_over_the_limit_gets_no_cash_orders_but_still_gets_prepaid_ones(): void
    {
        $driver = $this->driverHolding(10_000_100);

        $this->assertSame(DriverEligibility::CASH_LIMIT, $this->eligibility->reject($driver, $this->order(OrderPaymentMethod::Cash), $this->branch));
        $this->assertNull($this->eligibility->reject($driver, $this->order(OrderPaymentMethod::Mpesa), $this->branch));
    }

    #[Test]
    public function exactly_at_the_limit_or_in_the_warning_band_still_gets_cash_orders(): void
    {
        $atLimit = $this->driverHolding(10_000_000);
        $this->assertNull($this->eligibility->reject($atLimit, $this->order(OrderPaymentMethod::Cash), $this->branch));

        $warned = $this->driverHolding(9_000_000);
        $this->assertNull($this->eligibility->reject($warned, $this->order(OrderPaymentMethod::Cash), $this->branch));
        $this->assertSame(CashLimits::WARNING, app(CashLimits::class)->assess($this->city->id, ['CDF' => 9_000_000])['level']);
    }

    #[Test]
    public function with_no_limit_anywhere_nothing_is_held_back(): void
    {
        $this->city->forceFill(['cash_limit_minor' => null, 'cash_warning_minor' => null])->save();
        $driver = $this->driverHolding(900_000_000);

        $this->assertNull($this->eligibility->reject($driver, $this->order(OrderPaymentMethod::Cash), $this->branch));
        $this->assertSame(CashLimits::NONE, app(CashLimits::class)->assess($this->city->id, ['CDF' => 900_000_000])['level']);
    }

    #[Test]
    public function a_city_without_its_own_limit_follows_the_platform_setting_with_a_warning_share(): void
    {
        $this->city->forceFill(['cash_limit_minor' => null, 'cash_warning_minor' => null])->save();
        config(['dispatch.cash_limit.limit_minor' => 5_000_000]);

        $limits = app(CashLimits::class)->forCity($this->city->id);
        $this->assertSame(5_000_000, $limits['limit_minor']);
        $this->assertSame(4_000_000, $limits['warning_minor']);
        $this->assertFalse($limits['limit_from_city']);

        $driver = $this->driverHolding(5_000_001);
        $this->assertSame(DriverEligibility::CASH_LIMIT, $this->eligibility->reject($driver, $this->order(OrderPaymentMethod::Cash), $this->branch));
    }

    #[Test]
    public function cash_in_another_currency_counts_at_the_rate_and_is_left_out_without_one(): void
    {
        $limits = app(CashLimits::class);

        // No USD rate: not counted, and said so.
        $assessed = $limits->assess($this->city->id, ['CDF' => 1_000_000, 'USD' => 5_000]);
        $this->assertSame(1_000_000, $assessed['held_minor']);
        $this->assertSame([['currency' => 'USD', 'held_minor' => 5_000]], $assessed['not_counted']);

        // 1 USD = 2850 CDF: 50 USD is 142 500 FC, over the 100 000 FC limit.
        $this->actingAs(User::factory()->admin()->create())
            ->postJson('/api/v1/admin/exchange-rates', ['base_currency' => 'USD', 'quote_currency' => 'CDF', 'rate' => '2850'], ['Idempotency-Key' => 'rate-1'])
            ->assertCreated();
        $assessed = $limits->assess($this->city->id, ['USD' => 5_000]);
        $this->assertSame(14_250_000, $assessed['held_minor']);
        $this->assertSame(CashLimits::OVER, $assessed['level']);
    }

    #[Test]
    public function the_driver_sees_what_they_hold_how_much_to_hand_in_and_where(): void
    {
        $this->city->forceFill(['cash_hand_in_note' => 'Bureau TastyLife, avenue du Commerce, Gombe. 8 h - 18 h.'])->save();
        $driver = $this->driverHolding(12_000_000);

        $this->actingAs($driver->user)->getJson('/api/v1/driver/cash')
            ->assertOk()
            ->assertJsonPath('data.level', 'over')
            ->assertJsonPath('data.cash_orders_paused', true)
            ->assertJsonPath('data.held_minor', 12_000_000)
            ->assertJsonPath('data.limit_minor', 10_000_000)
            ->assertJsonPath('data.over_by_minor', 2_000_000)
            // Back to the warning amount.
            ->assertJsonPath('data.to_hand_in_minor', 4_000_000)
            ->assertJsonPath('data.used_percent', 100)
            ->assertJsonPath('data.currency', 'CDF')
            ->assertJsonPath('data.hand_in.note', 'Bureau TastyLife, avenue du Commerce, Gombe. 8 h - 18 h.')
            ->assertJsonPath('data.held.0.currency', 'CDF');

        $calm = $this->driverHolding(1_000_000);
        $this->actingAs($calm->user)->getJson('/api/v1/driver/cash')
            ->assertOk()
            ->assertJsonPath('data.level', 'ok')
            ->assertJsonPath('data.cash_orders_paused', false)
            ->assertJsonPath('data.to_hand_in_minor', 0)
            ->assertJsonPath('data.used_percent', 10);
    }

    #[Test]
    public function finance_lists_drivers_over_the_limit_first_then_those_warned(): void
    {
        $over = $this->driverHolding(15_000_000);
        $warned = $this->driverHolding(9_000_000);
        $this->driverHolding(1_000_000);

        $rows = $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/v1/admin/drivers/cash-limits')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $rows);
        $this->assertSame([$over->public_id, 'over'], [$rows[0]['driver_id'], $rows[0]['level']]);
        $this->assertSame([$warned->public_id, 'warning'], [$rows[1]['driver_id'], $rows[1]['level']]);
        $this->assertSame(5_000_000, $rows[0]['over_by_minor']);
    }

    #[Test]
    public function a_driver_cannot_open_the_finance_list(): void
    {
        $driver = $this->driverHolding(0);

        $this->actingAs($driver->user)->getJson('/api/v1/admin/drivers/cash-limits')->assertForbidden();
    }

    #[Test]
    public function administrators_set_the_limit_per_city_with_the_warning_below_it(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->patchJson("/api/v1/admin/cities/{$this->city->public_id}", [
            'cash_limit_minor' => 20_000_000,
            'cash_warning_minor' => 15_000_000,
            'cash_hand_in_note' => 'Au bureau de Gombe.',
        ])->assertOk();

        $this->city->refresh();
        $this->assertSame(20_000_000, (int) $this->city->cash_limit_minor);
        $this->assertSame('Au bureau de Gombe.', $this->city->cash_hand_in_note);

        // A warning above the limit (the stored one) is refused.
        $this->actingAs($admin)->patchJson("/api/v1/admin/cities/{$this->city->public_id}", ['cash_warning_minor' => 25_000_000])
            ->assertStatus(422);

        $city = collect($this->actingAs($admin)->getJson('/api/v1/admin/cities')->assertOk()->json('data'))
            ->firstWhere('id', $this->city->public_id);
        $this->assertSame(20_000_000, $city['cash_limit_in_force']['limit_minor']);
        $this->assertTrue($city['cash_limit_in_force']['limit_from_city']);
    }
}
