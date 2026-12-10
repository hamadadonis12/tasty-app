<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Earnings\EarningsLedger;
use App\Application\Money\ExchangeRates;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Currency;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money labelled with the currency it is in (audit NF-050, NF-127).
 *
 * A driver carrying a dollar order is paid in dollars, converted from the
 * franc rates; an owner whose restaurant sells in dollars reads a headline
 * in dollars, not a franc headline that says zero.
 */
final class CurrencyReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->admin = User::factory()->admin()->create();
        config(['dispatch.payout.base_centimes' => 150000, 'dispatch.payout.per_ring_centimes' => 40000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dollarBranch(): Branch
    {
        $restaurant = Restaurant::factory()->create(['currency' => 'USD']);

        return Branch::factory()->create(['restaurant_id' => $restaurant->id]);
    }

    private function dollarRate(string $rate = '2500'): void
    {
        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, $rate, CarbonImmutable::now()->subDay(), $this->admin);
    }

    #[Test]
    public function a_dollar_order_pays_its_driver_in_dollars_at_the_rate(): void
    {
        config(['events.outbox.enabled' => true]);
        $this->dollarRate();
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->dollarBranch()->id, 'currency' => 'USD']);

        $delivery = app(DispatchService::class)->dispatch($order);

        $francs = 150000 + ((int) $delivery->dropoff_grid_distance * 40000);
        $this->assertSame('USD', $delivery->getAttribute('payout_currency'));
        $this->assertSame((int) round($francs / 2500), $delivery->payout_centimes);

        // The event says which currency the amount is in.
        $created = OutboxMessage::query()->where('type', 'delivery.created')->latest('id')->firstOrFail();
        $this->assertSame('USD', $created->getAttribute('payload')['data']['payout_currency']);

        // The earning and its breakdown are in dollars too: the franc base,
        // converted at the same rate.
        $delivery->forceFill(['driver_id' => Driver::query()->firstOrFail()->id])->save();
        $earning = app(EarningsLedger::class)->recordFor($delivery);
        $this->assertSame('USD', $earning?->getAttribute('currency'));
        $this->assertSame(60, $earning?->breakdown['base_centimes']);
        $this->assertSame($delivery->payout_centimes - 60, $earning?->breakdown['distance_centimes']);
    }

    #[Test]
    public function with_no_rate_entered_the_payout_stays_in_francs_and_says_so(): void
    {
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->dollarBranch()->id, 'currency' => 'USD']);

        $delivery = app(DispatchService::class)->dispatch($order);

        $this->assertSame('CDF', $delivery->getAttribute('payout_currency'));
        $this->assertSame(150000 + ((int) $delivery->dropoff_grid_distance * 40000), $delivery->payout_centimes);
    }

    #[Test]
    public function a_reassigned_delivery_keeps_its_payout_currency(): void
    {
        $this->dollarRate();
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->dollarBranch()->id, 'currency' => 'USD']);
        $delivery = app(DispatchService::class)->dispatch($order);

        $replacement = app(DeliveryStateMachine::class)->reassign($delivery, $this->admin, 'Driver phone off');

        $this->assertSame('USD', $replacement->fresh()?->getAttribute('payout_currency'));
        $this->assertSame($delivery->payout_centimes, $replacement->fresh()?->payout_centimes);
    }

    #[Test]
    public function a_drivers_total_is_in_their_citys_currency_with_others_listed_apart(): void
    {
        $driver = Driver::factory()->approved()->create();

        foreach ([['CDF', 300000], ['CDF', 200000], ['USD', 150]] as [$currency, $amount]) {
            $order = Order::factory()->status(OrderStatus::Delivered)->create(['currency' => $currency]);
            $delivery = Delivery::factory()->create([
                'order_id' => $order->id,
                'driver_id' => $driver->id,
                'stage' => 'delivered',
                'branch_h3' => '8a2a1072b59ffff', 'customer_h3' => '8a2a1072b59ffff',
                'payout_centimes' => $amount,
                'payout_currency' => $currency,
            ]);
            DriverEarning::create([
                'driver_id' => $driver->id, 'delivery_id' => $delivery->id, 'amount_centimes' => $amount,
                'currency' => $currency, 'breakdown' => [], 'earned_at' => now(),
            ]);
        }

        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings?period=today')
            ->assertOk()
            ->assertJsonPath('data.total_centimes', 500000)
            ->assertJsonPath('data.currency', 'CDF')
            ->assertJsonPath('data.total_by_currency', ['CDF' => 500000, 'USD' => 150])
            ->assertJsonCount(3, 'data.entries');

        $this->assertEqualsCanonicalizing(['CDF', 'CDF', 'USD'], array_column(
            $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings?period=today')->json('data.entries'),
            'currency',
        ));
    }

    #[Test]
    public function a_dollar_restaurants_report_headline_is_in_dollars(): void
    {
        $branch = $this->dollarBranch();
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $branch->restaurant_id, 'user_id' => $owner->id]);

        foreach ([['USD', 2000], ['USD', 3000], ['CDF', 900000]] as [$currency, $total]) {
            Order::factory()->status(OrderStatus::Delivered)->create([
                'branch_id' => $branch->id, 'currency' => $currency, 'total_centimes' => $total, 'delivered_at' => now(),
            ]);
        }

        $this->actingAs($owner)->getJson("/api/v1/owner/branches/{$branch->public_id}/reports")
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.revenue_centimes', 5000)
            ->assertJsonPath('data.average_order_centimes', 2500)
            ->assertJsonPath('data.revenue_by_currency', ['CDF' => 900000, 'USD' => 5000])
            ->assertJsonPath('data.average_order_by_currency', ['CDF' => 900000, 'USD' => 2500])
            ->assertJsonPath('data.by_branch.0.currency', 'USD')
            ->assertJsonPath('data.by_branch.0.revenue_centimes', 5000);
    }
}
