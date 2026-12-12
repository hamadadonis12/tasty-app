<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cancelling a very late order for a full refund (HungerStation plan S4).
 *
 * Once the arrival window's end is more than 20 minutes behind and the
 * driver has not picked the order up, the customer may cancel it; picked up,
 * they are offered a support case instead. Without an arrival estimate (no
 * driver yet) the order counts as promised an hour after it was placed.
 */
final class LateCancelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Customer $customer;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', 'UTC'));
        $this->user = User::factory()->create();
        $this->customer = Customer::factory()->create(['user_id' => $this->user->id]);
        $this->branch = Branch::factory()->create(['restaurant_id' => Restaurant::factory()->create()->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function order(OrderStatus $status, int $placedMinutesAgo, array $attributes = []): Order
    {
        return Order::factory()->create($attributes + [
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'status' => $status,
            'placed_at' => now()->subMinutes($placedMinutesAgo),
            'accepted_at' => now()->subMinutes(max(0, $placedMinutesAgo - 2)),
        ]);
    }

    private function delivery(Order $order, DeliveryStage $stage, int $etaMinutesFromNow): Delivery
    {
        return Delivery::factory()->forOrder($order)->carriedBy(Driver::factory()->readyInGombe()->create(), $stage)
            ->create(['dropoff_eta_at' => now()->addMinutes($etaMinutesFromNow)]);
    }

    /** @return array<string, mixed>|null */
    private function lateCancel(Order $order): ?array
    {
        return $this->actingAs($this->user)->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()->json('data.late_cancel');
    }

    private function cancel(Order $order): TestResponse
    {
        return $this->actingAs($this->user)->postJson("/api/v1/customer/orders/{$order->public_id}/cancel", [],
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    #[Test]
    public function an_order_stuck_in_the_kitchen_can_be_cancelled_for_a_full_refund(): void
    {
        $order = $this->order(OrderStatus::Preparing, 90, [
            'payment_method' => 'mpesa', 'paid_at' => now()->subMinutes(89), 'total_centimes' => 1100000,
        ]);
        $payment = Payment::create(['order_id' => $order->id, 'customer_id' => $this->customer->id, 'provider' => 'demo', 'method' => 'mpesa',
            'payer_last4' => '0001', 'amount_centimes' => 1100000, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded, 'succeeded_at' => now()->subMinutes(89)]);

        $late = $this->lateCancel($order);
        // No estimate yet: promised an hour after it was placed, open 20 minutes later.
        $this->assertSame(now()->subMinutes(30)->toIso8601String(), $late['promised_by']);
        $this->assertSame(now()->subMinutes(10)->toIso8601String(), $late['opens_at']);
        $this->assertTrue($late['available']);
        $this->assertFalse($late['support_instead']);
        $this->assertSame(1100000, $late['refund_centimes']);

        $this->cancel($order)->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_code', 'late_order')
            ->assertJsonPath('data.late_cancel', null);

        // The money goes back through the usual refund path.
        $this->assertNotNull($payment->fresh()->refund_required_at);
        Queue::assertPushed(RefundPayment::class, fn (RefundPayment $job): bool => $job->paymentId === $payment->id);

        // Told in the customer's words, without blame.
        $this->actingAs($this->user)->getJson("/api/v1/customer/orders/{$order->public_id}", ['Accept-Language' => 'fr'])
            ->assertJsonPath('data.cancellation_reason', 'Vous avez annulé cette commande parce qu’elle était en retard. Tout ce que vous avez payé vous est remboursé intégralement.');
    }

    #[Test]
    public function not_before_twenty_minutes_past_the_promise(): void
    {
        $order = $this->order(OrderStatus::Accepted, 70);

        $late = $this->lateCancel($order);
        $this->assertFalse($late['available']);
        $this->assertSame(now()->addMinutes(10)->toIso8601String(), $late['opens_at']);
        // Paid in cash on delivery: nothing to give back.
        $this->assertSame(0, $late['refund_centimes']);

        // Not late yet: the answer an accepted order always had.
        $this->cancel($order)->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION')
            ->assertJsonPath('error.details.hint', 'restaurant_already_accepted');
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->travel(10)->minutes();
        $this->assertTrue($this->lateCancel($order)['available']);
        $this->cancel($order)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    #[Test]
    public function the_arrival_window_the_customer_sees_decides_once_there_is_one(): void
    {
        // Placed two hours ago, but the driver's estimate is still ahead.
        $order = $this->order(OrderStatus::Dispatched, 120);
        $delivery = $this->delivery($order, DeliveryStage::ToRestaurant, -10);

        $late = $this->lateCancel($order);
        $window = $this->actingAs($this->user)->getJson("/api/v1/customer/orders/{$order->public_id}")->json('data.arrival');
        $this->assertSame($window['to'], $late['promised_by']);
        $this->assertFalse($late['available']);

        // Window over by more than 20 minutes: the driver is freed with it.
        $delivery->forceFill(['dropoff_eta_at' => now()->subMinutes(40)])->save();
        $this->assertTrue($this->lateCancel($order)['available']);

        $this->cancel($order)->assertOk()->assertJsonPath('data.cancellation_code', 'late_order');
        $this->assertSame(DeliveryStage::Cancelled, $delivery->fresh()->stage);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    #[Test]
    public function picked_up_already_offers_a_support_case_instead(): void
    {
        $order = $this->order(OrderStatus::PickedUp, 120);
        $this->delivery($order, DeliveryStage::ToCustomer, -40);

        $late = $this->lateCancel($order);
        $this->assertFalse($late['available']);
        $this->assertTrue($late['support_instead']);

        $this->cancel($order)->assertStatus(409)
            ->assertJsonPath('error.details.hint', 'picked_up')
            ->assertJsonPath('error.details.support_instead', true);
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
    }

    #[Test]
    public function a_driver_picking_up_between_the_read_and_the_lock_wins(): void
    {
        $order = $this->order(OrderStatus::Dispatched, 120);
        $this->delivery($order, DeliveryStage::AtRestaurant, -40);

        // The pickup lands after the controller read the order, before the lock.
        $done = false;
        Order::retrieved(function (Order $read) use ($order, &$done): void {
            if ($done || $read->getKey() !== $order->getKey() || ! in_array('cancel', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
                return;
            }
            $done = true;
            Order::query()->whereKey($order->getKey())->update(['status' => OrderStatus::PickedUp->value]);
        });

        $this->cancel($order)->assertStatus(409)->assertJsonPath('error.details.hint', 'picked_up');
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
    }

    #[Test]
    public function the_rule_stays_out_of_the_way_where_it_does_not_apply(): void
    {
        // Not accepted yet: free to cancel the usual way.
        $placed = $this->order(OrderStatus::Placed, 200);
        $this->assertNull($this->lateCancel($placed));
        $this->actingAs($this->user)->getJson("/api/v1/customer/orders/{$placed->public_id}")->assertJsonPath('data.can_cancel', true);

        // Collected at the counter, finished, or switched off.
        $this->assertNull($this->lateCancel($this->order(OrderStatus::Preparing, 200, ['fulfilment' => 'pickup'])));
        $this->assertNull($this->lateCancel($this->order(OrderStatus::Delivered, 200)));
        config(['orders.late_cancel.enabled' => false]);
        $stuck = $this->order(OrderStatus::Preparing, 200);
        $this->assertNull($this->lateCancel($stuck));
        $this->cancel($stuck)->assertStatus(409)->assertJsonPath('error.details.hint', 'restaurant_already_accepted');
    }
}
