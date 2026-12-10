<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Features\FeatureFlags;
use App\Application\Orders\OrderStateMachine;
use App\Application\Payments\PaymentService;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Infrastructure\Payments\SimulatedPaymentGateway;
use App\Infrastructure\Payments\UnconfiguredPaymentGateway;
use App\Infrastructure\Payments\WebhookSignature;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\RealtimeEvent;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Paying at checkout (tracker CA-14, RM-21, RM-24).
 *
 * The way to pay chosen at checkout goes with the order. A mobile-money order
 * is held from the restaurant until its payment is confirmed, is cancelled
 * and released if the payment never comes, and is refunded through the
 * gateway - once - if it is cancelled after it was paid. Cash flows as it
 * always has.
 */
final class CheckoutPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Lab Classic',
            'price_centimes' => 850000,
        ]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);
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
    private function quote(array $extra = []): array
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
        ] + $extra)->assertOk()->json('data');
    }

    /** @param  array<string, mixed>  $extra */
    private function place(array $extra = [], ?string $key = null): TestResponse
    {
        $quote = $this->quote(array_intersect_key($extra, array_flip(['loyalty_points', 'discount_code'])));
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
                'client_payable_centimes' => $quote['payable_total_centimes'],
            ] + $extra);
    }

    private function startPayment(Order $order, array $body = ['phone' => '0890001234']): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", $body);
    }

    private function providerSays(Payment $payment, string $outcome = 'succeeded', ?string $eventId = null, ?array $amount = null): TestResponse
    {
        $body = (string) json_encode([
            'event_id' => $eventId ?? (string) Str::uuid(),
            'reference' => $payment->provider_reference,
            'outcome' => $outcome,
        ] + ($amount ?? ['amount_centimes' => $payment->amount_centimes, 'currency' => $payment->currency]));

        return $this->call('POST', '/api/v1/payments/webhooks/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TASTYLIFE_SIGNATURE' => WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret')),
        ], $body);
    }

    private function ownerSees(Order $order): bool
    {
        $this->forgetAuthenticatedUser();
        $ids = $this->actingAs($this->owner)
            ->getJson("/api/v1/owner/branches/{$this->branch->public_id}/orders?live=1")
            ->assertOk()->json('data.*.id');

        return in_array($order->public_id, (array) $ids, true);
    }

    private function paidMobileMoneyOrder(): Order
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $this->startPayment($order)->assertCreated();
        $this->providerSays(Payment::query()->sole())->assertOk();

        return $order->fresh();
    }

    // --- CA-14: the way to pay is the API's to offer --------------------------

    #[Test]
    public function the_api_says_which_ways_to_pay_exist_and_whether_payments_are_simulated(): void
    {
        $options = $this->getJson('/api/v1/customer/payment-options')->assertOk()->json('data');

        $this->assertSame(['cash', 'mpesa', 'orange_money', 'airtel_money'], array_column($options['methods'], 'id'));
        $this->assertSame([false, true, true, true], array_column($options['methods'], 'prepaid'));
        $this->assertSame([true, true, true, true], array_column($options['methods'], 'available'));
        $this->assertSame('cash', $options['default_method']);
        // The testing environment's gateway moves no money, and says so.
        $this->assertTrue($options['simulated']);
    }

    #[Test]
    public function with_no_real_gateway_only_cash_is_offered_and_nothing_is_called_simulated(): void
    {
        $this->app->instance(PaymentGateway::class, new UnconfiguredPaymentGateway);

        $options = $this->getJson('/api/v1/customer/payment-options')->assertOk()->json('data');

        $this->assertSame([true, false, false, false], array_column($options['methods'], 'available'));
        $this->assertFalse($options['simulated'], 'A build that cannot take mobile money must not show a demo notice.');

        $this->place(['payment_method' => 'mpesa'])->assertStatus(409)
            ->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');
        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function mobile_money_switched_off_by_flag_is_not_offered_or_accepted(): void
    {
        app(FeatureFlags::class)->override('mobile-money-payments', 'off', User::factory()->admin()->create(), 'test');

        $options = $this->getJson('/api/v1/customer/payment-options')->assertOk()->json('data');
        $this->assertSame([true, false, false, false], array_column($options['methods'], 'available'));
        $this->assertFalse($options['simulated']);

        $this->place(['payment_method' => 'airtel_money'])->assertStatus(409)
            ->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');
    }

    #[Test]
    public function the_way_to_pay_chosen_at_checkout_is_stored_with_the_order(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated()
            ->assertJsonPath('data.payment_method', 'orange_money')
            ->assertJsonPath('data.awaiting_payment', true);

        $order = Order::query()->sole();
        $this->assertSame('orange_money', $order->paymentMethod()->value);
        $this->assertTrue($order->payment_due_at->equalTo(now()->addMinutes((int) config('payments.order_payment_timeout_minutes'))));
        $this->assertNull($order->paid_at);
        $this->assertSame('awaiting_payment', $order->paymentState());
    }

    #[Test]
    public function an_order_without_a_way_to_pay_is_cash_as_before(): void
    {
        $this->place()->assertCreated()
            ->assertJsonPath('data.payment_method', 'cash')
            ->assertJsonPath('data.awaiting_payment', false);

        $order = Order::query()->sole();
        $this->assertNull($order->payment_due_at);
        $this->assertSame('cash_on_delivery', $order->paymentState());
        // Cash flows as today: the restaurant sees it at once.
        $this->assertTrue($this->ownerSees($order));
    }

    #[Test]
    public function an_unknown_way_to_pay_is_refused(): void
    {
        $this->place(['payment_method' => 'card'])->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method'], 'error.details');
    }

    #[Test]
    public function the_payment_is_started_on_the_network_chosen_at_checkout(): void
    {
        $this->place(['payment_method' => 'mpesa'])->assertCreated();
        $order = Order::query()->sole();

        // No network named: the order's own is used.
        $this->startPayment($order)->assertCreated()->assertJsonPath('data.method', 'mpesa')
            ->assertJsonPath('data.amount_centimes', $order->total_centimes);
    }

    #[Test]
    public function a_different_network_from_the_one_chosen_is_refused(): void
    {
        $this->place(['payment_method' => 'mpesa'])->assertCreated();

        $this->startPayment(Order::query()->sole(), ['method' => 'airtel_money', 'phone' => '0890001234'])
            ->assertStatus(422)->assertJsonValidationErrors(['method'], 'error.details');
        $this->assertSame(0, Payment::query()->count());
    }

    // --- RM-21: one payment request per order --------------------------------

    #[Test]
    public function retries_and_double_taps_never_make_a_second_charge(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();

        $key = (string) Str::uuid();
        $first = $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", ['phone' => '0890001234'])->json('data.id');
        // The same request retried after a lost answer...
        $retry = $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", ['phone' => '0890001234'])->json('data.id');
        // ...and a second tap with a new key.
        $tap = $this->startPayment($order)->json('data.id');

        $this->assertSame($first, $retry);
        $this->assertSame($first, $tap);
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, PaymentEvent::query()->where('to_status', 'processing')->count(), 'The phone was prompted twice.');
    }

    // --- RM-21: held until paid ----------------------------------------------

    #[Test]
    public function the_restaurant_does_not_see_or_start_an_order_until_it_is_paid(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();

        $this->assertFalse($this->ownerSees($order));
        $this->actingAs($this->owner)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertNotFound();
        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])->assertNotFound();

        // Nothing else can start it either.
        try {
            app(OrderStateMachine::class)->transition($order, OrderStatus::Accepted);
            $this->fail('An unpaid order was accepted.');
        } catch (DomainException $e) {
            $this->assertSame('awaiting_payment', $e->details['hint']);
        }

        // The restaurant was never sent the new-order event.
        $this->assertFalse(RealtimeEvent::query()->where('type', 'order.changed')->whereIn('audience_type', ['branch', 'restaurant'])->exists());
        $this->assertTrue(RealtimeEvent::query()->where('type', 'order.changed')->where('audience_type', 'customer')->exists());
    }

    #[Test]
    public function a_confirmed_payment_releases_the_order_to_the_restaurant_once(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $this->startPayment($order)->assertCreated();
        $payment = Payment::query()->sole();

        $this->providerSays($payment, eventId: 'evt-paid')->assertOk();
        $this->providerSays($payment, eventId: 'evt-paid')->assertOk();

        $order = $order->fresh();
        $this->assertNotNull($order->paid_at);
        $this->assertFalse($order->isAwaitingPayment());
        $this->assertSame('paid', $order->paymentState());
        $this->assertTrue($this->ownerSees($order));
        $this->assertSame(1, RealtimeEvent::query()->where('type', 'order.changed')->where('audience_type', 'branch')->count());

        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'accepted'])->assertOk();
    }

    #[Test]
    public function a_failed_payment_keeps_the_order_held_and_can_be_tried_again(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();
        $this->startPayment($order)->assertCreated();
        $this->providerSays(Payment::query()->sole(), 'failed')->assertOk();

        $this->assertTrue($order->fresh()->isAwaitingPayment());
        $this->assertFalse($this->ownerSees($order));

        $this->startPayment($order)->assertCreated()->assertJsonPath('data.status', 'processing');
        $this->assertSame(2, Payment::query()->count());
    }

    #[Test]
    public function the_time_to_accept_counts_from_the_payment(): void
    {
        $this->place(['payment_method' => 'orange_money'])->assertCreated();
        $order = Order::query()->sole();

        // Paid twelve minutes after it was placed.
        Carbon::setTestNow(now()->addMinutes(12));
        $this->startPayment($order)->assertCreated();
        $this->providerSays(Payment::query()->sole())->assertOk();

        // Sixteen minutes after placing, four after paying: still the
        // restaurant's to accept.
        Carbon::setTestNow(now()->addMinutes(4));
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();
        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);

        Carbon::setTestNow(now()->addMinutes((int) config('orders.accept_within_minutes')));
        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    // --- RM-24: unpaid orders expire and release what they held ---------------

    #[Test]
    public function an_unpaid_order_expires_and_gives_back_stock_points_and_its_code(): void
    {
        BranchMenuItem::query()->updateOrCreate(
            ['branch_id' => $this->branch->id, 'menu_item_id' => $this->burger->id],
            ['stock_count' => 5, 'availability' => 'available'],
        );
        app(LoyaltyLedger::class)->adjust($this->customer, 500, User::factory()->admin()->create(), 'test');
        DiscountCode::create([
            'code' => 'WELCOME10', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);

        $this->place(['payment_method' => 'mpesa', 'loyalty_points' => 200, 'discount_code' => 'WELCOME10'])->assertCreated();
        $order = Order::query()->sole();
        $this->assertSame(4, (int) BranchMenuItem::query()->value('stock_count'));
        $this->assertSame(300, app(LoyaltyLedger::class)->balanceFor($this->customer));

        // Not yet due: nothing happens.
        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);

        Carbon::setTestNow(now()->addMinutes((int) config('payments.order_payment_timeout_minutes') + 1));
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $order = $order->fresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('payment_not_received', $order->cancellation_code);
        $this->assertSame(5, (int) BranchMenuItem::query()->value('stock_count'));
        $this->assertSame(500, app(LoyaltyLedger::class)->balanceFor($this->customer));
        $this->assertSame('released', DiscountRedemption::query()->sole()->getAttribute('status'));
        // The restaurant never heard of it, even as a cancellation.
        $this->assertFalse(RealtimeEvent::query()->whereIn('audience_type', ['branch', 'restaurant'])->exists());

        // The customer can order again.
        $this->place()->assertCreated();
    }

    #[Test]
    public function a_payment_being_approved_at_the_deadline_is_given_its_time_first(): void
    {
        $this->place(['payment_method' => 'mpesa'])->assertCreated();
        $order = Order::query()->sole();

        Carbon::setTestNow(now()->addMinutes((int) config('payments.order_payment_timeout_minutes') - 1));
        $this->startPayment($order)->assertCreated();

        Carbon::setTestNow(now()->addMinutes(2));
        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Placed, $order->fresh()->status, 'Cancelled under a customer typing their PIN.');

        // The provider never answers: the payment is given up, then the order.
        Carbon::setTestNow(now()->addMinutes((int) config('payments.processing_timeout_minutes') + 1));
        $this->artisan('payments:expire-stuck')->assertSuccessful();
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(PaymentStatus::Cancelled, Payment::query()->sole()->status);
    }

    #[Test]
    public function a_payment_cannot_be_started_once_the_time_to_pay_has_run_out(): void
    {
        $this->place(['payment_method' => 'mpesa'])->assertCreated();

        Carbon::setTestNow(now()->addMinutes((int) config('payments.order_payment_timeout_minutes') + 1));

        $this->startPayment(Order::query()->sole())->assertStatus(409)
            ->assertJsonPath('error.code', 'PAYMENT_NOT_POSSIBLE')
            ->assertJsonPath('error.details.hint', 'payment_expired');
    }

    #[Test]
    public function cash_and_paid_orders_never_expire(): void
    {
        $this->place()->assertCreated();
        $cash = Order::query()->sole();

        Carbon::setTestNow(now()->addHour());
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::Placed, $cash->fresh()->status);
    }

    #[Test]
    public function the_expiry_job_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('orders:expire-unpaid')->assertSuccessful();
    }

    // --- RM-21: refund on cancel -----------------------------------------------

    #[Test]
    public function cancelling_a_paid_order_refunds_it_through_the_gateway_once(): void
    {
        $gateway = $this->countingGateway();
        $order = $this->paidMobileMoneyOrder();

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, reason: 'test');

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentStatus::Refunded, $payment->status);
        $this->assertNotNull($payment->refund_required_at);
        $this->assertNotNull($payment->refunded_at);
        $this->assertStringStartsWith('SIM-RF-', (string) $payment->refund_reference);
        $this->assertSame('refunded', $order->fresh()->paymentState());
        $this->assertSame(1, $gateway->refunds);

        // Asked again - a retried job, a second cancellation - nothing moves.
        app(PaymentService::class)->refund($payment);
        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Cancelled, reason: 'again');
        $this->assertSame(1, $gateway->refunds);
        $this->assertSame(1, PaymentEvent::query()->where('to_status', 'refunded')->count());
    }

    #[Test]
    public function a_customer_cancelling_a_paid_order_before_the_restaurant_accepts_is_refunded(): void
    {
        $order = $this->paidMobileMoneyOrder();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(PaymentStatus::Refunded, Payment::query()->sole()->status);
    }

    #[Test]
    public function a_provider_that_errors_is_asked_again_with_the_same_key(): void
    {
        $gateway = $this->countingGateway(failFirst: true);
        $order = $this->paidMobileMoneyOrder();

        try {
            app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, reason: 'test');
        } catch (\RuntimeException) {
            // The queued job fails and is retried by the queue.
        }

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNull($payment->refund_requested_at, 'The claim must be released for the retry.');

        app(PaymentService::class)->refund($payment);

        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(2, $gateway->refunds);
        $this->assertCount(1, array_unique($gateway->keys), 'Each attempt must carry the same idempotency key.');
    }

    #[Test]
    public function a_refund_the_provider_finishes_later_is_completed_by_its_callback(): void
    {
        $this->countingGateway(answer: 'pending');
        $order = $this->paidMobileMoneyOrder();

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, reason: 'test');
        $payment = Payment::query()->sole();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->refund_reference);

        // A refund callback for the wrong amount is not applied.
        Log::spy();
        $this->providerSays($payment, 'refunded', amount: ['amount_centimes' => 1, 'currency' => 'CDF'])->assertOk();
        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        Log::shouldHaveReceived('critical')->once();

        $this->providerSays($payment, 'refunded', eventId: 'rf-1')->assertOk()->assertJsonPath('data.status', 'refunded');
        $this->providerSays($payment, 'refunded', eventId: 'rf-1')->assertOk();
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(1, PaymentEvent::query()->where('to_status', 'refunded')->count());
    }

    #[Test]
    public function with_no_gateway_to_refund_through_the_money_stays_flagged_for_operations(): void
    {
        $order = $this->paidMobileMoneyOrder();
        $this->app->instance(PaymentGateway::class, new UnconfiguredPaymentGateway);
        $this->app->forgetInstance(PaymentService::class);

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, reason: 'test');

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->refund_required_at);
        $this->assertSame('PROVIDER_NOT_CONFIGURED', $payment->refund_failure_reason);
        $this->assertSame('refund_required', $order->fresh()->paymentState());
    }

    #[Test]
    public function an_order_paid_in_full_by_points_needs_no_payment(): void
    {
        app(LoyaltyLedger::class)->adjust($this->customer, 100000, User::factory()->admin()->create(), 'test');
        $lines = [['item_id' => $this->burger->public_id, 'quantity' => 1]];

        // A pickup has no delivery fee, so the points cover all of it.
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id, 'fulfilment' => 'pickup', 'lines' => $lines, 'loyalty_points' => 8500,
        ])->assertOk()->json('data');
        $this->assertSame(0, $quote['payable_total_centimes']);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id, 'fulfilment' => 'pickup', 'lines' => $lines,
                'quote_id' => $quote['quote']['id'], 'client_total_centimes' => $quote['total_centimes'],
                'client_payable_centimes' => 0, 'loyalty_points' => 8500, 'payment_method' => 'mpesa',
            ])->assertCreated()->assertJsonPath('data.awaiting_payment', false);

        $order = Order::query()->sole();
        $this->assertNotNull($order->paid_at);
        $this->assertTrue($this->ownerSees($order));
        $this->startPayment($order)->assertStatus(409)->assertJsonPath('error.details.hint', 'nothing_to_pay');
    }

    /**
     * The simulated gateway, counting refund requests.
     */
    private function countingGateway(string $answer = 'succeeded', bool $failFirst = false): object
    {
        $gateway = new class(SimulatedPaymentGateway::fromConfig(), $answer, $failFirst) implements PaymentGateway
        {
            public int $refunds = 0;

            /** @var list<string> */
            public array $keys = [];

            public function __construct(private readonly SimulatedPaymentGateway $inner, private readonly string $answer, private bool $failFirst) {}

            public function initiate(Payment $payment, string $payerE164): array
            {
                return $this->inner->initiate($payment, $payerE164);
            }

            public function refund(Payment $payment, string $idempotencyKey): array
            {
                $this->refunds++;
                $this->keys[] = $idempotencyKey;

                if ($this->failFirst) {
                    $this->failFirst = false;

                    throw new \RuntimeException('Provider timed out.');
                }

                $answer = $this->inner->refund($payment, $idempotencyKey);

                return ['reference' => $answer['reference'], 'status' => $this->answer, 'failure_reason' => null];
            }

            public function parseCallback(string $rawBody, array $headers): ?array
            {
                return $this->inner->parseCallback($rawBody, $headers);
            }

            public function name(): string
            {
                return $this->inner->name();
            }

            public function isSimulated(): bool
            {
                return true;
            }

            public function acceptsPayments(): bool
            {
                return true;
            }
        };

        $this->app->instance(PaymentGateway::class, $gateway);
        $this->app->forgetInstance(PaymentService::class);

        return $gateway;
    }
}
