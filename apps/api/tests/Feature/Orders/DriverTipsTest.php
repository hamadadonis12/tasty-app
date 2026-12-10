<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Earnings\EarningsLedger;
use App\Application\Handover\HandoverService;
use App\Application\Orders\OrderStateMachine;
use App\Application\Settlements\Reconciliation;
use App\Application\Settlements\SettlementGenerator;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Events\TipConfirmed;
use App\Infrastructure\Payments\WebhookSignature;
use App\Listeners\RecordTipForDriver;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverCashEntry;
use App\Models\DriverEarning;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tips for drivers (tracker #54).
 *
 * A tip is chosen at checkout or added within a day of delivery. All of it is
 * the driver's: it shows in their earnings and statements, and never in the
 * restaurant's revenue, commission or statement. In cash, the driver collects
 * it with the order and statements do not pay it a second time.
 */
final class DriverTipsTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private const TIP = 100000;

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    private User $owner;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        config(['dispatch.auto_dispatch' => false]);

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);

        $this->driver = Driver::factory()->readyInGombe()->create();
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

    /** @param  array<string, mixed>  $extra */
    private function place(array $extra = []): TestResponse
    {
        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
        ] + array_intersect_key($extra, array_flip(['tip_centimes', 'fulfilment'])))->assertOk()->json('data');

        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'] ?? null,
                'client_total_centimes' => $quote['total_centimes'],
                'client_payable_centimes' => $quote['payable_total_centimes'],
            ] + $extra);
    }

    private function providerSays(Payment $payment, string $outcome = 'succeeded'): TestResponse
    {
        $body = (string) json_encode([
            'event_id' => (string) Str::uuid(),
            'reference' => $payment->provider_reference,
            'outcome' => $outcome,
            'amount_centimes' => $payment->amount_centimes,
            'currency' => $payment->currency,
        ]);

        return $this->call('POST', '/api/v1/payments/webhooks/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TASTYLIFE_SIGNATURE' => WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret')),
        ], $body);
    }

    private function deliver(Order $order): Delivery
    {
        $machine = app(OrderStateMachine::class);
        foreach ([OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready] as $to) {
            $machine->transition($order->fresh(), $to, $this->owner);
        }

        $delivery = app(DispatchService::class)->dispatch($order->fresh());
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived] as $stage) {
            $delivery = app(DeliveryStateMachine::class)->advance($delivery, $stage, $this->driver);
        }

        $handover = app(HandoverService::class);

        return $handover->verify($delivery, $this->driver, $handover->issue($delivery));
    }

    private function tipAfterDelivery(Order $order, int $amount = self::TIP): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/tip", [
                'amount_centimes' => $amount, 'method' => 'mpesa', 'phone' => '0810001234',
            ]);
    }

    private function settleLastWeek(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
        $city = City::query()->findOrFail($this->driver->getAttribute('city_id'));
        app(SettlementGenerator::class)->generate($city, CarbonImmutable::parse('2026-11-30 00:00:00', 'UTC'), CarbonImmutable::parse('2026-12-07 00:00:00', 'UTC'));
    }

    // --- Checkout -----------------------------------------------------------

    #[Test]
    public function checkout_offers_tips_and_adds_the_tip_to_what_is_paid_not_to_the_order_total(): void
    {
        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
            'tip_centimes' => self::TIP,
        ])->assertOk()->json('data');

        $this->assertTrue($quote['tips']['enabled']);
        $this->assertSame([50000, 100000, 200000], $quote['tips']['presets']);
        $this->assertSame($quote['total_centimes'] + self::TIP, $quote['payable_total_centimes']);

        $this->place(['tip_centimes' => self::TIP])->assertCreated()
            ->assertJsonPath('data.tip_centimes', self::TIP)
            ->assertJsonPath('data.tip.source', 'checkout')
            ->assertJsonPath('data.amount_due_centimes', $quote['total_centimes'] + self::TIP)
            ->assertJsonPath('data.total_centimes', $quote['total_centimes']);
    }

    #[Test]
    public function a_tip_above_the_cap_or_on_a_pickup_is_refused(): void
    {
        $this->place(['tip_centimes' => 5000001])->assertStatus(422);
        $this->place(['tip_centimes' => self::TIP, 'fulfilment' => 'pickup', 'address_id' => null])->assertStatus(409)
            ->assertJsonPath('error.code', 'TIP_NOT_ALLOWED');
        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function a_cash_tip_is_collected_at_the_door_and_is_the_drivers_but_never_the_restaurants(): void
    {
        $this->place(['tip_centimes' => self::TIP])->assertCreated();
        $order = Order::query()->sole();

        // The driver is told to collect the order and the tip.
        $this->forgetAuthenticatedUser();

        $delivery = $this->deliver($order);
        $order = $order->fresh();

        $this->assertSame($order->total_centimes + self::TIP, $order->cash_collected_centimes);

        $tip = DriverEarning::query()->where('kind', 'tip')->sole();
        $this->assertSame(self::TIP, $tip->amount_centimes);
        $this->assertSame($delivery->id, $tip->delivery_id);
        $this->assertTrue($tip->collectedInCash());

        // The driver sees it per delivery and in the period's totals.
        $this->forgetAuthenticatedUser();
        $earnings = $this->actingAs(User::query()->findOrFail($this->driver->user_id))
            ->getJson('/api/v1/driver/earnings')->assertOk()->json('data');
        $this->assertSame(1, $earnings['delivery_count']);
        $this->assertSame(self::TIP, $earnings['entries'][0]['tip_centimes']);
        $this->assertTrue($earnings['entries'][0]['tip_in_cash']);
        $this->assertSame(self::TIP, $earnings['totals'][0]['tips_centimes']);
        $this->assertSame($delivery->payout_centimes + self::TIP, $earnings['totals'][0]['total_centimes']);

        // The restaurant's revenue is the order total; the tip is shown as the driver's.
        $this->forgetAuthenticatedUser();
        $report = $this->actingAs($this->owner)->getJson("/api/v1/owner/branches/{$this->branch->public_id}/reports")->assertOk()->json('data');
        $this->assertSame($order->total_centimes, $report['revenue_centimes']);
        $this->actingAs($this->owner)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.driver_tip_centimes', self::TIP)
            ->assertJsonPath('data.total_centimes', $order->total_centimes);

        // Statements: the restaurant is settled on the food, the driver on
        // the trip only - the cash tip is already in their hand.
        $this->settleLastWeek();
        $restaurant = SettlementStatement::query()->where('party_type', 'restaurant')->sole();
        $this->assertSame($order->subtotal_centimes, $restaurant->gross_minor);
        $driver = SettlementStatement::query()->where('party_type', 'driver')->sole();
        $this->assertSame($delivery->payout_centimes, $driver->gross_minor);
        $this->assertFalse(SettlementLine::query()->where('kind', 'tip')->exists());

        // And the day reconciles: cash collected is the order and its tip.
        $report = app(Reconciliation::class)->run(City::query()->findOrFail($this->branch->city_id), CarbonImmutable::parse('2026-12-03', 'Africa/Kinshasa'));
        $this->assertSame(1, $report->orders_checked);
        $this->assertSame(0, $report->mismatch_count);
    }

    #[Test]
    public function a_tip_paid_by_mobile_money_is_in_the_one_payment_and_paid_on_with_the_drivers_statement(): void
    {
        $this->place(['tip_centimes' => self::TIP, 'payment_method' => 'mpesa'])->assertCreated();
        $order = Order::query()->sole();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", ['phone' => '0810001234'])->assertCreated()
            ->assertJsonPath('data.amount_centimes', $order->total_centimes + self::TIP);
        $this->providerSays(Payment::query()->sole())->assertOk();

        $delivery = $this->deliver($order->fresh());
        $this->assertNull($order->fresh()->cash_collected_at);
        $this->assertFalse(DriverEarning::query()->where('kind', 'tip')->sole()->collectedInCash());

        $this->settleLastWeek();
        $driver = SettlementStatement::query()->where('party_type', 'driver')->sole();
        $this->assertSame($delivery->payout_centimes + self::TIP, $driver->gross_minor);
        $this->assertSame(self::TIP, (int) SettlementLine::query()->where('kind', 'tip')->sole()->gross_minor);
    }

    #[Test]
    public function a_cancelled_order_pays_no_tip_and_a_prepaid_one_is_refunded_whole(): void
    {
        $this->place(['tip_centimes' => self::TIP, 'payment_method' => 'mpesa'])->assertCreated();
        $order = Order::query()->sole();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", ['phone' => '0810001234'])->assertCreated();
        $this->providerSays(Payment::query()->sole())->assertOk();

        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Cancelled, $this->owner, 'test');

        $payment = Payment::query()->sole();
        $this->assertSame($order->total_centimes + self::TIP, $payment->amount_centimes);
        $this->assertNotNull($payment->refund_required_at);
        $this->assertSame(0, DriverEarning::query()->count());
    }

    // --- After delivery -----------------------------------------------------

    #[Test]
    public function a_tip_added_after_delivery_is_paid_on_its_own_and_goes_to_the_driver(): void
    {
        $this->place()->assertCreated();
        $order = Order::query()->sole();
        $this->deliver($order);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.tip.amount_centimes', 0)
            ->assertJsonPath('data.tip.can_add_until', now()->addDay()->toIso8601String());

        $this->tipAfterDelivery($order)->assertCreated()
            ->assertJsonPath('data.purpose', 'tip')
            ->assertJsonPath('data.amount_centimes', self::TIP);

        // Nothing is the driver's until the money is confirmed.
        $this->assertSame(0, $order->fresh()->tip_centimes);
        $this->providerSays(Payment::query()->where('purpose', 'tip')->sole())->assertOk();

        $order = $order->fresh();
        $this->assertSame(self::TIP, $order->tip_centimes);
        $this->assertSame('after_delivery', $order->tip_source);
        // How the order was paid has not changed: cash at the door.
        $this->assertSame('cash_on_delivery', $order->paymentState());

        $tip = DriverEarning::query()->where('kind', 'tip')->sole();
        $this->assertSame($this->driver->id, $tip->driver_id);
        $this->assertFalse($tip->collectedInCash());

        // Once per order.
        $this->tipAfterDelivery($order)->assertStatus(409)->assertJsonPath('error.code', 'TIP_NOT_ALLOWED');
    }

    #[Test]
    public function a_tip_after_delivery_is_refused_before_delivery_and_after_a_day(): void
    {
        $this->place()->assertCreated();
        $order = Order::query()->sole();

        $this->tipAfterDelivery($order)->assertStatus(409)->assertJsonPath('error.details.reason', 'not_delivered');

        $this->deliver($order);
        Carbon::setTestNow(now()->addHours(25));

        $this->tipAfterDelivery($order)->assertStatus(409)->assertJsonPath('error.details.reason', 'too_late');
        $this->assertSame(0, Payment::query()->count());
    }

    // --- Review fixes (PR #52 review A8, A9) ----------------------------------

    #[Test]
    public function a_tip_after_delivery_is_credited_by_a_queued_retried_job_once(): void
    {
        $this->place()->assertCreated();
        $order = Order::query()->sole();
        $this->deliver($order);

        Queue::fake();
        $this->tipAfterDelivery($order)->assertCreated();
        $this->providerSays(Payment::query()->where('purpose', 'tip')->sole())->assertOk();

        // On the order at once; the driver's credit is a queued job that is
        // retried if it fails, so the provider's own retry is not needed.
        $this->assertSame(self::TIP, $order->fresh()->tip_centimes);
        Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === RecordTipForDriver::class);
        $this->assertGreaterThan(1, (new RecordTipForDriver(app(EarningsLedger::class)))->tries);

        // Run twice (a retry after a lost acknowledgement): one credit.
        $listener = app(RecordTipForDriver::class);
        $listener->handle(new TipConfirmed((int) $order->id));
        $listener->handle(new TipConfirmed((int) $order->id));
        $this->assertSame(1, DriverEarning::query()->where('kind', 'tip')->count());
    }

    #[Test]
    public function a_cash_tip_is_never_picked_up_by_a_later_statement_either(): void
    {
        $this->place(['tip_centimes' => self::TIP])->assertCreated();
        $this->deliver(Order::query()->sole());
        $this->settleLastWeek();

        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00', 'UTC'));
        $city = City::query()->findOrFail($this->driver->getAttribute('city_id'));
        app(SettlementGenerator::class)->generate($city, CarbonImmutable::parse('2026-12-07 00:00:00', 'UTC'), CarbonImmutable::parse('2026-12-14 00:00:00', 'UTC'));

        $this->assertSame(1, SettlementStatement::query()->where('party_type', 'driver')->count());
        $this->assertFalse(SettlementLine::query()->where('kind', 'tip')->exists());
    }

    // --- With the cash ledger and statements (PR #52 review B1, B2) ---------

    #[Test]
    public function statement_lines_may_be_cash_held_and_tips_alike(): void
    {
        $definition = (string) DB::selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'settlement_lines_kind_known'")->def;
        foreach (['order', 'delivery', 'tip', 'adjustment', 'cash'] as $kind) {
            $this->assertStringContainsString("'{$kind}'", $definition);
        }

        // One week with a tip paid online and cash held: both lines written.
        $this->place(['tip_centimes' => self::TIP, 'payment_method' => 'mpesa'])->assertCreated();
        $prepaid = Order::query()->sole();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$prepaid->public_id}/payments", ['phone' => '0810001234'])->assertCreated();
        $this->providerSays(Payment::query()->sole())->assertOk();
        $this->deliver($prepaid->fresh());

        $this->place()->assertCreated();
        $this->deliver(Order::query()->latest('id')->first());

        $this->settleLastWeek();
        $kinds = SettlementLine::query()->pluck('kind')->all();
        $this->assertContains('tip', $kinds);
        $this->assertContains('cash', $kinds);
    }

    #[Test]
    public function the_driver_holds_the_order_total_for_tastylife_and_keeps_the_cash_tip(): void
    {
        $this->place(['tip_centimes' => self::TIP])->assertCreated();
        $order = Order::query()->sole();
        $this->deliver($order);
        $order = $order->fresh();

        // Taken at the door: order and tip. Held for TastyLife: the order.
        $this->assertSame($order->total_centimes + self::TIP, $order->cash_collected_centimes);
        $this->assertSame([(int) $order->total_centimes], DriverCashEntry::query()->where('kind', 'collected')->pluck('amount_minor')->map(fn ($a): int => (int) $a)->all());

        // The statement takes back at most the cash held - never the tip,
        // which is not paid by the statement either.
        $this->settleLastWeek();
        $this->assertFalse(SettlementLine::query()->where('kind', 'tip')->exists());
        $held = (int) DriverCashEntry::query()->sum('amount_minor');
        $deducted = (int) SettlementLine::query()->where('kind', 'cash')->sum('cash_held_minor');
        $this->assertSame((int) $order->total_centimes, $held + $deducted);

        $report = app(Reconciliation::class)->run(City::query()->findOrFail($this->branch->city_id), CarbonImmutable::parse('2026-12-03', 'Africa/Kinshasa'));
        $this->assertSame(0, $report->mismatch_count);
    }
}
