<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Application\Orders\OrderStateMachine;
use App\Application\Payments\PaymentService;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentStatus;
use App\Infrastructure\Payments\SimulatedPaymentGateway;
use App\Infrastructure\Payments\UnconfiguredPaymentGateway;
use App\Infrastructure\Payments\WebhookSignature;
use App\Jobs\RefundPayment;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Mobile-money payments, through the simulated gateway.
 *
 * The gateway is simulated; the state machine, the idempotency and the
 * webhook verification are not, and are what these tests are about.
 */
final class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $this->order = Order::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => Branch::factory()->create()->id,
            'status' => OrderStatus::Placed,
            'total_centimes' => 1_250_000,
            // Paid by mobile money: a cash order is never paid here (review F2).
            'payment_method' => 'orange_money',
        ]);
    }

    private function pay(?string $key = null)
    {
        return $this->actingAs($this->user)
            ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$this->order->public_id}/payments", [
                'method' => 'orange_money',
                'phone' => '0890001234',
            ]);
    }

    /** @param  array<string, mixed>  $paid  what the provider reports was paid */
    private function providerSays(Payment $payment, string $outcome = 'succeeded', ?string $signature = null, ?string $eventId = null, ?array $paid = null)
    {
        $body = json_encode([
            'event_id' => $eventId ?? (string) Str::uuid(),
            'reference' => $payment->provider_reference,
            'outcome' => $outcome,
        ] + ($paid ?? ['amount_centimes' => $payment->amount_centimes, 'currency' => $payment->currency]));

        return $this->call('POST', '/api/v1/payments/webhooks/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TASTYLIFE_SIGNATURE' => $signature ?? WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret')),
        ], $body);
    }

    #[Test]
    public function starting_a_payment_hands_it_to_the_provider_for_the_order_total(): void
    {
        $this->pay()
            ->assertCreated()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.amount_centimes', 1_250_000)
            ->assertJsonPath('data.payer', '••••1234')
            ->assertJsonPath('data.simulated', true);

        $payment = Payment::sole();
        $this->assertStringStartsWith('SIM-', $payment->provider_reference);
        $this->assertSame(['pending', 'processing'], $payment->events()->orderBy('id')->pluck('to_status')->all());
    }

    #[Test]
    public function the_full_number_is_never_kept(): void
    {
        $this->pay()->assertCreated();

        $this->assertStringNotContainsString('890001234', json_encode(Payment::sole()->toArray()));
    }

    #[Test]
    public function a_second_tap_is_the_same_payment(): void
    {
        $first = $this->pay()->json('data.id');
        $second = $this->pay()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function a_second_tap_while_the_first_is_still_starting_does_not_prompt_the_phone_again(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();
        $reference = $payment->provider_reference;
        $events = $payment->events()->count();

        // The moment between creating the payment and the provider answering:
        // a second request finds it still pending.
        $payment->forceFill(['status' => PaymentStatus::Pending])->save();

        $this->pay()->assertSuccessful();

        $payment->refresh();
        $this->assertSame($reference, $payment->provider_reference, 'the provider was asked to charge again');
        $this->assertSame($events, $payment->events()->count());
        $this->assertSame(1, Payment::count());
    }

    #[Test]
    public function only_a_signed_callback_marks_it_paid(): void
    {
        $this->pay();
        $payment = Payment::sole();

        $this->providerSays($payment)->assertOk()->assertJsonPath('data.status', 'succeeded');

        $this->assertSame('succeeded', $payment->fresh()->status->value);
        $this->assertNotNull($payment->fresh()->succeeded_at);
    }

    #[Test]
    public function a_forged_or_stale_callback_changes_nothing(): void
    {
        $this->pay();
        $payment = Payment::sole();

        $this->providerSays($payment, signature: 't='.time().',v1=forged')->assertUnauthorized();
        $this->providerSays($payment, signature: WebhookSignature::sign('{}', 'wrong-secret'))->assertUnauthorized();

        $body = json_encode(['event_id' => 'e', 'reference' => $payment->provider_reference, 'outcome' => 'succeeded']);
        $old = WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret'), time() - 3600);
        $this->providerSays($payment, signature: $old)->assertUnauthorized();

        $this->assertSame('processing', $payment->fresh()->status->value);
    }

    #[Test]
    public function the_same_callback_delivered_twice_is_applied_once(): void
    {
        $this->pay();
        $payment = Payment::sole();

        $this->providerSays($payment, eventId: 'evt-1')->assertOk();
        $this->providerSays($payment, eventId: 'evt-1')->assertOk();

        $this->assertSame(1, PaymentEvent::where('provider_event_id', 'evt-1')->count());
    }

    #[Test]
    public function a_paid_order_cannot_be_paid_again(): void
    {
        $this->pay();
        $this->providerSays(Payment::sole())->assertOk();

        $this->pay()->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_ALREADY_MADE');
    }

    #[Test]
    public function after_a_failure_the_customer_can_try_again(): void
    {
        $this->pay();
        $this->providerSays(Payment::sole(), 'failed')->assertOk()->assertJsonPath('data.status', 'failed');

        $this->pay()->assertCreated()->assertJsonPath('data.status', 'processing');
        $this->assertSame(2, Payment::count());
    }

    #[Test]
    public function success_reported_for_a_payment_that_already_failed_is_flagged_for_a_person(): void
    {
        Log::spy();
        $this->pay();
        $payment = Payment::sole();
        $this->providerSays($payment, 'failed')->assertOk();

        $this->providerSays($payment, 'succeeded')->assertOk();

        // The money moved: it is refunded through the provider (review F11),
        // and a person is still told.
        $this->assertSame('refunded', $payment->fresh()->status->value);
        $this->assertNotNull($payment->fresh()->late_succeeded_at);
        Log::shouldHaveReceived('critical')->once();
    }

    #[Test]
    public function a_cancelled_order_cannot_be_paid_for(): void
    {
        $this->order->forceFill(['status' => OrderStatus::Cancelled])->save();

        $this->pay()->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_NOT_POSSIBLE');
    }

    #[Test]
    public function nobody_else_can_pay_for_or_see_the_payment(): void
    {
        $this->pay();
        $stranger = User::factory()->create();
        Customer::factory()->create(['user_id' => $stranger->id]);

        $this->actingAs($stranger)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$this->order->public_id}/payments", ['method' => 'mpesa', 'phone' => '0890000000'])
            ->assertNotFound();
        $this->actingAs($stranger)->getJson('/api/v1/customer/payments/'.Payment::sole()->public_id)->assertNotFound();
    }

    #[Test]
    public function the_simulate_command_answers_through_the_webhook_path(): void
    {
        $this->pay();
        $payment = Payment::sole();

        $this->artisan('payments:simulate', ['payment' => $payment->public_id])->assertSuccessful();

        $this->assertSame('succeeded', $payment->fresh()->status->value);
        $this->assertSame('provider', $payment->events()->latest('id')->first()->source);
    }

    #[Test]
    public function outside_local_and_testing_payments_are_refused_until_a_real_gateway_exists(): void
    {
        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(PaymentGateway::class);

        $this->assertInstanceOf(UnconfiguredPaymentGateway::class, app(PaymentGateway::class));
        $this->assertNotInstanceOf(SimulatedPaymentGateway::class, app(PaymentGateway::class));
    }

    #[Test]
    public function a_payment_the_provider_never_answers_for_stops_blocking_the_customer(): void
    {
        $this->pay()->assertCreated();
        $stuck = Payment::sole();
        $this->assertSame(PaymentStatus::Processing, $stuck->status);

        $this->travel((int) config('payments.processing_timeout_minutes') + 1)->minutes();
        $this->artisan('payments:expire-stuck')->assertSuccessful();

        // Audit NF-021: given up, so a new attempt is a new payment.
        $this->assertSame(PaymentStatus::Cancelled, $stuck->fresh()->status);
        $this->forgetAuthenticatedUser();
        $this->pay()->assertCreated();
        $this->assertSame(2, Payment::count());
    }

    #[Test]
    public function cancelling_an_order_stops_a_waiting_payment(): void
    {
        $this->pay()->assertCreated();

        app(OrderStateMachine::class)
            ->transition($this->order->fresh(), OrderStatus::Cancelled, reason: 'test');

        // Audit NF-022: a late approval cannot take the money.
        $this->assertSame(PaymentStatus::Cancelled, Payment::sole()->status);
    }

    #[Test]
    public function cancelling_a_paid_order_flags_the_money_and_gives_it_back(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $this->assertSame('paid', $this->order->fresh()->paymentState());

        app(OrderStateMachine::class)
            ->transition($this->order->fresh(), OrderStatus::Cancelled, reason: 'test');

        // Audit NF-022: owed back, and visible as such. Tracker RM-21: the
        // refund is then made through the gateway (the simulated one here).
        $this->assertNotNull(Payment::sole()->refund_required_at);
        $this->assertNotNull(Payment::sole()->refunded_at);
        $this->assertSame('refunded', $this->order->fresh()->paymentState());
    }

    #[Test]
    public function pr50_review_1_a_repeated_success_with_a_new_event_id_is_a_duplicate_not_a_refund(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();

        // The provider sends the same news again, under a new event id.
        $this->providerSays(Payment::sole())->assertOk();

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNull($payment->refund_required_at);
        $this->assertNull($payment->late_succeeded_at);
        $this->assertSame('paid', $this->order->fresh()->paymentState());

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_due')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function nf152_a_repeated_success_that_reports_another_amount_never_flags_a_paid_order(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();

        // The repeat leaves the amount out, then reports a different one.
        $this->providerSays(Payment::sole(), paid: [])->assertOk();
        $this->providerSays(Payment::sole(), paid: ['amount_centimes' => 1, 'currency' => 'USD'])->assertOk();

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNull($payment->refund_required_at);
        $this->assertSame('paid', $this->order->fresh()->paymentState());
        // Both repeats are on the record, as ignored.
        $this->assertSame(2, $payment->events()->where('details->ignored_outcome', 'succeeded')->count());

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_due')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function pr50_review_1_a_repeated_late_success_is_refunded_once(): void
    {
        $this->pay()->assertCreated();
        app(OrderStateMachine::class)->transition($this->order->fresh(), OrderStatus::Cancelled, reason: 'test');
        $this->providerSays(Payment::sole())->assertOk();
        $lateAt = Payment::sole()->late_succeeded_at;

        $this->providerSays(Payment::sole())->assertOk();

        $payment = Payment::sole();
        $this->assertSame(PaymentStatus::Refunded, $payment->status);
        $this->assertEquals($lateAt, $payment->late_succeeded_at);
        // One move to refunded; the repeat is only recorded as ignored.
        $this->assertSame(1, $payment->events()->where('to_status', 'refunded')->where('from_status', '!=', 'refunded')->count());
    }

    #[Test]
    public function review_f11_a_success_after_the_order_was_cancelled_is_refunded_automatically(): void
    {
        $this->pay()->assertCreated();
        app(OrderStateMachine::class)->transition($this->order->fresh(), OrderStatus::Cancelled, reason: 'test');
        $this->assertSame(PaymentStatus::Cancelled, Payment::sole()->status);

        // The customer approved on their phone anyway: the money moved.
        $this->providerSays(Payment::sole())->assertOk();

        $payment = Payment::sole();
        $this->assertNotNull($payment->late_succeeded_at);
        $this->assertSame(PaymentStatus::Refunded, $payment->status);
        $this->assertNotNull($payment->refunded_at);
        $this->assertStringStartsWith('SIM-RF-', (string) $payment->refund_reference);
        // The order stays cancelled.
        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);
    }

    #[Test]
    public function review_f11_a_success_after_the_payment_timed_out_is_refunded_and_listed_for_operations(): void
    {
        $this->pay()->assertCreated();
        $this->travel((int) config('payments.processing_timeout_minutes') + 1)->minutes();
        $this->artisan('payments:expire-stuck')->assertSuccessful();
        $this->assertSame(PaymentStatus::Cancelled, Payment::sole()->status);

        $this->providerSays(Payment::sole())->assertOk();
        $this->assertSame(PaymentStatus::Refunded, Payment::sole()->status);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=late_success')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_reference', $this->order->reference)
            ->assertJsonPath('data.0.status', 'refunded');
    }

    #[Test]
    public function a_refund_the_provider_did_not_answer_is_tried_again_before_operations_settle_it(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $payment = Payment::sole();
        $payment->forceFill(['refund_required_at' => now()])->save();

        $this->mock(PaymentGateway::class, function ($mock): void {
            $mock->shouldReceive('refund')->andThrow(new RuntimeException('provider timed out'));
            $mock->shouldReceive('name')->andReturn('simulated');
        });

        try {
            app(PaymentService::class)->refund($payment);
            $this->fail('The provider error must reach the job, so the refund is tried again.');
        } catch (RuntimeException) {
        }

        $payment = $payment->fresh();
        $this->assertNull($payment->refund_requested_at);
        $this->assertSame(PaymentService::REFUND_RETRYING, $payment->refund_failure_reason);

        // Still being tried: not on the list operations settle by hand, or
        // the customer could be paid back twice.
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')
            ->assertOk()->assertJsonCount(0, 'data');

        // The last try failed too: now it is for operations.
        (new RefundPayment($payment->id))->failed(new RuntimeException('provider timed out'));

        $this->assertSame('provider_error', $payment->fresh()->refund_failure_reason);
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function nf151_a_refund_paid_back_by_hand_is_recorded_and_never_made_again(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $payment = Payment::sole();
        $payment->forceFill(['refund_required_at' => now(), 'refund_failure_reason' => 'provider_error'])->save();
        $admin = User::factory()->admin()->create();
        $url = "/api/v1/admin/payments/{$payment->public_id}/refunded-by-hand";

        // A reference is required.
        $this->actingAs($admin)->postJson($url, [], ['Idempotency-Key' => 'h-0'])->assertStatus(422);

        $this->actingAs($admin)->postJson($url, ['reference' => 'MPESA-REV-123', 'note' => 'From the provider dashboard'], ['Idempotency-Key' => 'h-1'])
            ->assertOk()
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.refund_reference', 'manual:MPESA-REV-123');

        $payment = $payment->fresh();
        $this->assertNotNull($payment->refunded_at);
        $this->assertNotNull($payment->refund_requested_at);
        $this->assertSame(1, AuditLog::where('action', 'payment.refunded_by_hand')->count());
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')->assertOk()->assertJsonCount(0, 'data');

        // A later automatic refund does nothing: the gateway is never asked.
        $this->mock(PaymentGateway::class, fn ($mock) => $mock->shouldNotReceive('refund'));
        app(PaymentService::class)->refund($payment);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);

        // Marking it again is refused.
        $this->actingAs($admin)->postJson($url, ['reference' => 'again'], ['Idempotency-Key' => 'h-2'])
            ->assertStatus(409)->assertJsonPath('error.code', 'REFUND_NOT_SETTLEABLE');
    }

    #[Test]
    public function nf151_a_refund_still_with_the_provider_cannot_be_marked_paid_by_hand(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $payment = Payment::sole();
        // Asked of the provider, answer still to come.
        $payment->forceFill(['refund_required_at' => now(), 'refund_requested_at' => now()])->save();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/api/v1/admin/payments/{$payment->public_id}/refunded-by-hand", ['reference' => 'X'], ['Idempotency-Key' => 'h-3'])
            ->assertStatus(409);
        $this->assertNull($payment->fresh()->refunded_at);

        // Nobody without the finance permission may do it.
        $this->actingAs(User::factory()->create())->postJson("/api/v1/admin/payments/{$payment->public_id}/refunded-by-hand", ['reference' => 'X'], ['Idempotency-Key' => 'h-4'])
            ->assertForbidden();
    }

    #[Test]
    public function nf151_a_refund_the_provider_refused_can_be_marked_paid_by_hand(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $payment = Payment::sole();
        $payment->forceFill(['refund_required_at' => now()])->save();

        // The real refund, through a provider that says no.
        $this->mock(PaymentGateway::class, function ($mock): void {
            $mock->shouldReceive('refund')->once()->andReturn(['status' => 'refused', 'reference' => 'R-1', 'failure_reason' => 'insufficient_float']);
            $mock->shouldReceive('name')->andReturn('simulated');
        });
        app(PaymentService::class)->refund($payment);

        $payment = $payment->fresh();
        $this->assertNotNull($payment->refund_requested_at);
        $this->assertSame('insufficient_float', $payment->refund_failure_reason);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')->assertOk()->assertJsonCount(1, 'data');

        $url = "/api/v1/admin/payments/{$payment->public_id}/refunded-by-hand";
        $this->actingAs($admin)->postJson($url, ['reference' => 'DASH-9'], ['Idempotency-Key' => 'h-5'])
            ->assertOk()
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.refund_reference', 'manual:DASH-9');

        $payment = $payment->fresh();
        $this->assertNotNull($payment->refunded_at);
        $this->assertNull($payment->refund_failure_reason);
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')->assertOk()->assertJsonCount(0, 'data');

        // Once only.
        $this->actingAs($admin)->postJson($url, ['reference' => 'again'], ['Idempotency-Key' => 'h-6'])
            ->assertStatus(409)->assertJsonPath('error.code', 'REFUND_NOT_SETTLEABLE');
    }

    #[Test]
    public function nf151_marking_a_refund_by_hand_locks_the_order_before_the_payment(): void
    {
        $this->pay()->assertCreated();
        $this->providerSays(Payment::sole())->assertOk();
        $payment = Payment::sole();
        $payment->forceFill(['refund_required_at' => now(), 'refund_failure_reason' => 'provider_error'])->save();

        $locks = [];
        DB::listen(function (QueryExecuted $q) use (&$locks): void {
            if (preg_match('/^select .* from "(orders|payments)".* for update/s', strtolower($q->sql), $m) === 1) {
                $locks[] = $m[1];
            }
        });

        app(PaymentService::class)->refundedByHand($payment, User::factory()->admin()->create(), 'X-1', null);

        // docs/architecture/locking.md: order, then payment, on every path.
        $this->assertSame('orders', $locks[0] ?? null);
        $this->assertSame('payments', $locks[1] ?? null);
    }

    #[Test]
    public function review_f11_with_no_provider_to_refund_through_the_payment_stays_listed_as_due(): void
    {
        $this->pay()->assertCreated();
        app(OrderStateMachine::class)->transition($this->order->fresh(), OrderStatus::Cancelled, reason: 'test');
        $payment = Payment::sole();

        // The provider's callback lands, but no gateway is connected to
        // refund through any more.
        $this->app->instance(PaymentGateway::class, new UnconfiguredPaymentGateway);
        $payment->forceFill(['late_succeeded_at' => now(), 'refund_required_at' => now()])->save();
        app(PaymentService::class)->refund($payment);

        $payment = $payment->fresh();
        $this->assertSame(PaymentStatus::Cancelled, $payment->status);
        $this->assertNotNull($payment->refund_failure_reason);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?filter=refund_failed')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function a_delivered_order_cannot_be_paid_for_afterwards(): void
    {
        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();

        // Audit NF-023.
        $this->pay()->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_NOT_POSSIBLE');
    }

    // --- Audit NF-024: what the provider says was paid -------------------------

    #[Test]
    public function a_partial_payment_is_never_marked_paid(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();

        $this->providerSays($payment, paid: ['amount_centimes' => 500_000, 'currency' => 'CDF'])->assertOk();

        $payment = $payment->fresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame('amount_mismatch', $payment->failure_reason);
        $this->assertNotNull($payment->refund_required_at, 'The money that did move is flagged to be returned.');
        $this->assertNotSame('paid', $this->order->fresh()->paymentState());
        $this->assertSame(500_000, $payment->events()->latest('id')->first()?->details['reported_amount_centimes']);
    }

    #[Test]
    public function a_payment_in_another_currency_is_never_marked_paid(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();

        $this->providerSays($payment, paid: ['amount_centimes' => $payment->amount_centimes, 'currency' => 'USD'])->assertOk();

        $this->assertSame('currency_mismatch', $payment->fresh()->failure_reason);
        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
    }

    #[Test]
    public function a_success_that_does_not_say_how_much_is_never_marked_paid(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();

        $this->providerSays($payment, paid: [])->assertOk();

        $this->assertSame('amount_not_reported', $payment->fresh()->failure_reason);
    }

    #[Test]
    public function a_failure_needs_no_amount(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();

        $this->providerSays($payment, 'failed', paid: [])->assertOk();

        $payment = $payment->fresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertNull($payment->refund_required_at);
    }

    #[Test]
    public function the_full_amount_in_the_right_currency_is_paid(): void
    {
        $this->pay()->assertCreated();
        $payment = Payment::sole();

        $this->providerSays($payment, paid: ['amount_centimes' => $payment->amount_centimes, 'currency' => strtolower((string) $payment->currency)])->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame('paid', $this->order->fresh()->paymentState());
    }
}
