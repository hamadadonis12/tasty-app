<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Earnings\EarningsLedger;
use App\Application\Money\ExchangeRates;
use App\Application\Orders\OrderStateMachine;
use App\Application\Orders\OrderTips;
use App\Application\Settlements\Commission;
use App\Application\Settlements\DriverCashLedger;
use App\Application\Settlements\Reconciliation;
use App\Application\Settlements\SettlementGenerator;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\Currency;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverCashEntry;
use App\Models\DriverEarning;
use App\Models\DriverPayoutAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReconciliationMismatch;
use App\Models\SettlementAdjustment;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Cash a restaurant or a driver already holds is set against what they are
 * paid (review F1: cash pickups; review F4: the drivers' cash ledger).
 */
final class CashHeldSettlementTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private City $kinshasa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Wednesday 3 December; last week is Mon 24 Nov - Mon 1 Dec, Kinshasa time.
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->kinshasa = City::where('is_default', true)->firstOrFail();
        // 10% commission, nothing fixed.
        app(Commission::class)->addRule($this->restaurant, 1000, 0, 'CDF', CarbonImmutable::parse('2026-11-01'), $this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function generate(): array
    {
        [$start, $end] = SettlementGenerator::lastWeek($this->kinshasa);

        return app(SettlementGenerator::class)->generate($this->kinshasa, $start, $end);
    }

    /** A cash pickup collected at the counter on Thursday 26 November. */
    private function cashPickupCollected(): Order
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $order = Order::factory()->ready()->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'fulfilment' => 'pickup',
            'currency' => 'CDF',
            'subtotal_centimes' => 1000000,
            'delivery_fee_centimes' => 0,
            'total_centimes' => 1000000,
        ]);
        app(OrderStateMachine::class)->kitchenTransition($order, OrderStatus::Delivered, $this->owner);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        return $order->fresh();
    }

    // --- F1: cash pickups ----------------------------------------------------

    #[Test]
    public function review_f1_closing_a_cash_pickup_records_the_cash_at_the_counter(): void
    {
        $order = $this->cashPickupCollected();

        $this->assertSame(1000000, $order->cash_collected_centimes);
        $this->assertSame('restaurant', $order->getAttribute('cash_collected_by'));
        $this->assertNull($order->cash_collected_by_driver_id);
    }

    #[Test]
    public function review_f1_a_cash_pickup_statement_charges_the_commission_instead_of_paying_out(): void
    {
        $this->cashPickupCollected();

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'restaurant')->sole();
        $this->assertSame(1000000, $statement->gross_minor);
        $this->assertSame(100000, $statement->commission_minor);
        $this->assertSame(1000000, $statement->getAttribute('cash_held_minor'));
        // The restaurant owes TastyLife its commission; nothing is paid out.
        $this->assertSame(-100000, $statement->net_minor);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/statements/{$statement->public_id}")
            ->assertOk()
            ->assertJsonPath('data.balance', 'owed_by_party')
            ->assertJsonPath('data.cash_held_minor', 1000000)
            ->assertJsonPath('data.lines.0.cash_held_minor', 1000000)
            ->assertJsonPath('data.lines.0.net_minor', -100000);
    }

    #[Test]
    public function pr50_review_4_what_a_restaurant_owes_is_carried_to_its_next_statement(): void
    {
        $this->cashPickupCollected();
        $this->generate();

        $owing = SettlementStatement::where('party_type', 'restaurant')->sole();
        $this->assertSame('carried_forward', $owing->status);
        // Nothing to pay on it: it is settled through the next statement.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/statements/{$owing->public_id}/paid", ['payment_reference' => 'X'], ['Idempotency-Key' => 'p-1'])
            ->assertStatus(409);

        // The next week: a delivered order worth 9,000 FC net to the restaurant.
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $this->deliveredOrder();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'UTC'));
        $this->generate();

        $next = SettlementStatement::where('party_type', 'restaurant')->whereKeyNot($owing->id)->sole();
        $this->assertSame(-100000, $next->adjustments_minor);
        $this->assertSame(1000000 - 100000 - 100000, $next->net_minor);
        $this->assertSame('issued', $next->status);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/statements/{$next->public_id}")
            ->assertOk()
            ->assertJsonFragment(['reference' => 'carried_forward '.$owing->number, 'net_minor' => -100000]);
    }

    #[Test]
    public function pr50_review_4_the_admin_totals_keep_payouts_and_receivables_apart(): void
    {
        $this->cashPickupCollected();
        Carbon::setTestNow(Carbon::parse('2026-11-27 12:00:00', 'UTC'));
        $this->deliveredOrder(['branch_id' => Branch::factory()->create()->id]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->generate();
        // Put the owing statement back to issued, as one from before the
        // carry-forward would be (with no carried debt waiting).
        SettlementStatement::where('net_minor', '<', 0)->update(['status' => 'issued']);
        SettlementAdjustment::where('reason_code', 'carried_forward')->delete();

        $meta = $this->actingAs($this->admin)->getJson('/api/v1/admin/statements?party_type=restaurant')->assertOk()->json('meta');

        $this->assertSame([['currency' => 'CDF', 'net_minor' => 1000000]], $meta['owed_by_currency']);
        $this->assertSame([['currency' => 'CDF', 'net_minor' => 100000]], $meta['receivable_by_currency']);
    }

    #[Test]
    public function a_carried_debt_is_counted_as_owed_and_a_party_with_nothing_new_gets_no_statement(): void
    {
        $this->cashPickupCollected();
        $this->generate();
        $owing = SettlementStatement::where('party_type', 'restaurant')->sole();
        $this->assertSame('carried_forward', $owing->status);

        // Carried, not issued: still owed, so still in the admin's total.
        $meta = $this->actingAs($this->admin)->getJson('/api/v1/admin/statements?party_type=restaurant')->assertOk()->json('meta');
        $this->assertSame([['currency' => 'CDF', 'net_minor' => 100000]], $meta['receivable_by_currency']);
        $this->assertSame([], $meta['owed_by_currency']);

        // Two quiet weeks: no new statement holding only the old debt.
        foreach (['2026-12-10 10:00:00', '2026-12-17 10:00:00'] as $week) {
            Carbon::setTestNow(Carbon::parse($week, 'UTC'));
            $this->generate();
        }
        $this->assertSame(1, SettlementStatement::where('party_type', 'restaurant')->count());
        $this->assertNull(SettlementAdjustment::where('reason_code', 'carried_forward')->sole()->settlement_statement_id);

        // Their next order takes the debt; it is then in that statement's net,
        // not counted twice.
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
        $this->deliveredOrder();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $this->generate();
        $next = SettlementStatement::where('party_type', 'restaurant')->whereKeyNot($owing->id)->sole();
        $this->assertSame(1000000 - 100000 - 100000, $next->net_minor);
        $meta = $this->actingAs($this->admin)->getJson('/api/v1/admin/statements?party_type=restaurant')->assertOk()->json('meta');
        $this->assertSame([], $meta['receivable_by_currency']);
        $this->assertSame([['currency' => 'CDF', 'net_minor' => 800000]], $meta['owed_by_currency']);
    }

    #[Test]
    public function review_f1_a_pickup_closed_before_the_counter_was_recorded_is_still_held(): void
    {
        // Delivered before this fix: no cash recorded on the order.
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $this->deliveredOrder(['fulfilment' => 'pickup', 'subtotal_centimes' => 500000, 'delivery_fee_centimes' => 0, 'total_centimes' => 500000]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        $this->generate();

        $this->assertSame(-50000, SettlementStatement::where('party_type', 'restaurant')->sole()->net_minor);
    }

    #[Test]
    public function pr50_review_statements_read_payments_once_not_once_per_order(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        foreach (range(1, 5) as $i) {
            $this->deliveredOrder(['fulfilment' => 'pickup', 'subtotal_centimes' => 500000, 'delivery_fee_centimes' => 0, 'total_centimes' => 500000]);
        }
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        $reads = 0;
        DB::listen(function (QueryExecuted $q) use (&$reads): void {
            if (preg_match('/^select .* from "payments"/', strtolower($q->sql))) {
                $reads++;
            }
        });

        $this->generate();

        $this->assertSame(-250000, SettlementStatement::where('party_type', 'restaurant')->sole()->net_minor);
        $this->assertSame(1, $reads);
    }

    #[Test]
    public function review_f1_reconciliation_counts_a_cash_pickup_as_paid_at_the_counter(): void
    {
        $this->cashPickupCollected();

        $report = app(Reconciliation::class)->run($this->kinshasa, CarbonImmutable::parse('2026-11-26', 'Africa/Kinshasa'));

        $this->assertSame(1, $report->orders_checked);
        $this->assertSame(0, ReconciliationMismatch::where('code', 'not_paid')->count());
    }

    #[Test]
    public function review_f1_a_delivered_order_still_pays_the_restaurant_its_net(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $this->deliveredOrder();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'restaurant')->sole();
        $this->assertSame(0, $statement->getAttribute('cash_held_minor'));
        $this->assertSame(1000000 - 100000, $statement->net_minor);
    }

    // --- F4: the drivers' cash ----------------------------------------------

    /** A delivery last week that earned the driver 2,000 FC. */
    private function lastWeekDelivery(Driver $driver): Order
    {
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $order = $this->deliveredOrder(driver: $driver);
        app(EarningsLedger::class)->recordFor(Delivery::where('order_id', $order->id)->firstOrFail());
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));

        return $order;
    }

    #[Test]
    public function g121_a_drivers_statement_says_where_the_pay_goes(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $this->lastWeekDelivery($driver);
        DriverPayoutAccount::factory()->verified()->create(['driver_id' => $driver->id]);
        // A newer change, verified but still in its 24 hours: not used yet.
        DriverPayoutAccount::factory()->create([
            'driver_id' => $driver->id, 'status' => 'verified', 'verified_at' => now(),
            'label' => 'Airtel Money ••• 9000', 'network' => 'airtel_money', 'usable_from' => now()->addHours(5),
        ]);

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame('M-Pesa ••• 4521', $statement->getAttribute('payout_destination'));

        // Paid a day later: the new account is in use by then, and the
        // statement records where the money actually went.
        $this->travel(6)->hours();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/statements/{$statement->public_id}/paid", ['payment_reference' => 'MP-1'])
            ->assertOk()
            ->assertJsonPath('data.payout_destination', 'Airtel Money ••• 9000');
        $this->assertStringNotContainsString('+243810004521', (string) json_encode($statement->fresh()?->toArray()));
    }

    #[Test]
    public function review_f4_the_cash_a_driver_holds_is_taken_off_their_statement(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->lastWeekDelivery($driver);
        app(DriverCash::class)->collected($driver->id, $order->id, 150000, 'CDF');

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame(200000, $statement->gross_minor);
        $this->assertSame(150000, $statement->getAttribute('cash_held_minor'));
        $this->assertSame(50000, $statement->net_minor);
        $this->assertSame([], app(DriverCash::class)->heldBy($driver->id));

        // Running again takes nothing twice.
        $this->generate();
        $this->assertSame(1, DriverCashEntry::where('kind', 'deducted')->count());
    }

    #[Test]
    public function review_f4_cash_beyond_the_payout_stays_held_until_handed_in(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->lastWeekDelivery($driver);
        app(DriverCash::class)->collected($driver->id, $order->id, 500000, 'CDF');

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame(0, $statement->net_minor);
        $this->assertSame(['CDF' => 300000], app(DriverCash::class)->heldBy($driver->id));
    }

    /** A delivery last week paid in dollars: $10. */
    private function lastWeekDollarDelivery(Driver $driver): Order
    {
        $order = $this->lastWeekDelivery($driver);
        DriverEarning::where('delivery_id', Delivery::where('order_id', $order->id)->value('id'))->update(['currency' => 'USD', 'amount_centimes' => 1000]);

        return $order;
    }

    #[Test]
    public function pr50_review_3_franc_cash_is_set_against_a_dollar_payout_at_the_admin_rate(): void
    {
        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2850', CarbonImmutable::parse('2026-11-01'), $this->admin);
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->lastWeekDollarDelivery($driver);
        // 14,250 FC = $5.00 at 2,850 FC to the dollar.
        app(DriverCash::class)->collected($driver->id, $order->id, 1425000, 'CDF');

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame('USD', $statement->currency);
        $this->assertSame(500, $statement->getAttribute('cash_held_minor'));
        $this->assertSame(500, $statement->net_minor);
        $this->assertSame([], app(DriverCash::class)->heldBy($driver->id));

        $entry = DriverCashEntry::where('kind', 'deducted')->sole();
        $this->assertSame('CDF', $entry->getAttribute('currency'));
        $this->assertSame(-1425000, $entry->getAttribute('amount_minor'));
        $this->assertStringContainsString('2850', (string) $entry->getAttribute('note'));
    }

    #[Test]
    public function pr50_review_3_only_the_part_the_payout_covers_is_converted_and_taken(): void
    {
        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2850', CarbonImmutable::parse('2026-11-01'), $this->admin);
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->lastWeekDollarDelivery($driver);
        // 57,000 FC = $20.00, against a $10.00 payout.
        app(DriverCash::class)->collected($driver->id, $order->id, 5700000, 'CDF');

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame(0, $statement->net_minor);
        // $10.00 = 28,500 FC taken; 28,500 FC still held.
        $this->assertSame(['CDF' => 2850000], app(DriverCash::class)->heldBy($driver->id));
    }

    #[Test]
    public function pr50_review_3_without_a_rate_the_cash_stays_held_and_the_payout_is_untouched(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->lastWeekDollarDelivery($driver);
        app(DriverCash::class)->collected($driver->id, $order->id, 1425000, 'CDF');

        $this->generate();

        $statement = SettlementStatement::where('party_type', 'driver')->where('driver_id', $driver->id)->sole();
        $this->assertSame(1000, $statement->net_minor);
        $this->assertSame(['CDF' => 1425000], app(DriverCash::class)->heldBy($driver->id));
    }

    #[Test]
    public function review_f4_an_administrator_records_a_hand_in_on_the_record_and_never_more_than_held(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->deliveredOrder(driver: $driver);
        app(DriverCash::class)->collected($driver->id, $order->id, 300000, 'CDF');
        // The same collection again (a retried handover) counts once.
        app(DriverCash::class)->collected($driver->id, $order->id, 300000, 'CDF');

        $this->actingAs($this->admin)->getJson("/api/v1/admin/drivers/{$driver->public_id}/cash")
            ->assertOk()->assertJsonPath('data.held.0.held_minor', 300000);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/{$driver->public_id}/cash/hand-ins",
            ['amount_minor' => 400000, 'currency' => 'CDF'], ['Idempotency-Key' => 'h-1'])
            ->assertStatus(422);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/{$driver->public_id}/cash/hand-ins",
            ['amount_minor' => 100000, 'currency' => 'CDF', 'note' => 'Counted at the office'], ['Idempotency-Key' => 'h-2'])
            ->assertCreated()
            ->assertJsonPath('data.held.0.held_minor', 200000)
            ->assertJsonPath('data.entries.0.kind', 'handed_in')
            ->assertJsonPath('data.entries.0.amount_minor', -100000);

        $this->assertSame(1, AuditLog::where('action', 'driver_cash.handed_in')->count());
        $this->assertSame(['CDF' => 200000], app(DriverCashLedger::class)->heldBy($driver->id));
    }

    #[Test]
    public function review_f4_the_driver_app_is_told_the_cash_they_hold(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        $order = $this->deliveredOrder(driver: $driver);
        app(DriverCash::class)->collected($driver->id, $order->id, 120000, 'CDF');

        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.cash_held_centimes', 120000)
            ->assertJsonPath('data.cash_held.0.currency', 'CDF');
    }

    // --- Catch-up for money from before the fixes (PR #50 review) -----------

    #[Test]
    public function pr50_review_the_catch_up_backfills_driver_cash_once_and_corrects_settled_pickups_once(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        // Collected at the door before the ledger existed.
        $order = $this->deliveredOrder(driver: $driver);
        $order->forceFill(['cash_collected_centimes' => 1200000, 'cash_collected_at' => now()->subDay(), 'cash_collected_by_driver_id' => $driver->id, 'cash_collected_by' => 'driver'])->save();
        // A cash pickup paid out on a statement before the counter was counted.
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $pickup = $this->deliveredOrder(['fulfilment' => 'pickup', 'subtotal_centimes' => 500000, 'delivery_fee_centimes' => 0, 'total_centimes' => 500000]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->generate();
        SettlementLine::where('order_id', $pickup->id)->update(['cash_held_minor' => 0]);

        $this->artisan('settlements:cash-catch-up', ['--driver-cash-since' => '2026-11-01', '--correct-pickups' => true])
            ->expectsOutputToContain('Would record 1 driver cash collection(s)')
            ->assertSuccessful();
        $this->assertSame([], app(DriverCash::class)->heldBy($driver->id));

        foreach ([1, 2] as $run) {
            $this->artisan('settlements:cash-catch-up', ['--driver-cash-since' => '2026-11-01', '--correct-pickups' => true, '--apply' => true])->assertSuccessful();
        }

        $this->assertSame(['CDF' => 1200000], app(DriverCash::class)->heldBy($driver->id));
        $correction = SettlementAdjustment::where('reason_code', 'cash_pickup_correction')->sole();
        $this->assertSame(-500000, $correction->amount_minor);
        $this->assertSame($pickup->id, $correction->order_id);
    }

    #[Test]
    public function the_catch_up_leaves_the_drivers_checkout_tip_with_them(): void
    {
        $driver = Driver::factory()->approved()->create(['city_id' => $this->kinshasa->id]);
        // Total 12 000 FC plus a 1 000 FC tip chosen at checkout, both taken at the door.
        $order = $this->deliveredOrder(['tip_centimes' => 100000, 'tip_source' => OrderTips::CHECKOUT], driver: $driver);
        $order->forceFill(['cash_collected_centimes' => 1300000, 'cash_collected_at' => now()->subDay(), 'cash_collected_by_driver_id' => $driver->id, 'cash_collected_by' => 'driver'])->save();
        // Points covered the whole total: only the tip was paid, and it is the driver's.
        $tipOnly = $this->deliveredOrder(['total_centimes' => 0, 'tip_centimes' => 50000, 'tip_source' => OrderTips::CHECKOUT], driver: $driver);
        $tipOnly->forceFill(['cash_collected_centimes' => 50000, 'cash_collected_at' => now()->subDay(), 'cash_collected_by_driver_id' => $driver->id, 'cash_collected_by' => 'driver'])->save();

        $this->artisan('settlements:cash-catch-up', ['--driver-cash-since' => '2026-11-01', '--apply' => true])->assertSuccessful();

        $this->assertSame(['CDF' => 1200000], app(DriverCash::class)->heldBy($driver->id));
        $this->assertSame(0, DriverCashEntry::where('order_id', $tipOnly->id)->count());
    }

    #[Test]
    public function the_catch_up_never_charges_a_restaurant_for_a_pickup_paid_online(): void
    {
        // An old pickup reads as "cash" (the way to pay was not recorded then)
        // but was paid online, and later flagged for a refund by a dispute.
        Carbon::setTestNow(Carbon::parse('2026-11-26 12:00:00', 'UTC'));
        $pickup = $this->deliveredOrder(['fulfilment' => 'pickup', 'subtotal_centimes' => 500000, 'delivery_fee_centimes' => 0, 'total_centimes' => 500000]);
        Payment::create(['order_id' => $pickup->id, 'customer_id' => $this->customer->id, 'provider' => 'demo', 'method' => 'mpesa', 'payer_last4' => '0001',
            'amount_centimes' => 500000, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded, 'succeeded_at' => now(), 'refund_required_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->generate();
        SettlementLine::where('order_id', $pickup->id)->update(['cash_held_minor' => 0]);

        $this->artisan('settlements:cash-catch-up', ['--correct-pickups' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame(0, SettlementAdjustment::where('reason_code', 'cash_pickup_correction')->count());
    }
}
