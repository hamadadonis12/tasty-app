<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Wallet\WalletLedger;
use App\Domain\Accounts\AdminRole;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Cancel and refund from the admin order page (portal redesign, Dec 2026):
 * the order is cancelled with a reason, a paid order is refunded the usual
 * way, and who pays gets a charge on their next statement.
 */
final class AdminCancelOrderTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        $this->buildShop();
        // 12 000 FC: under the support limit in the test settings.
        $this->order = $this->deliveredOrder(['status' => OrderStatus::Accepted, 'delivered_at' => null, 'payment_method' => 'mpesa', 'paid_at' => now()]);
        // The driver is on the way to the restaurant: a live delivery.
        Delivery::query()->where('order_id', $this->order->id)->update(['stage' => DeliveryStage::Assigned->value, 'delivered_at' => null]);
        Payment::factory()->create([
            'order_id' => $this->order->id, 'customer_id' => $this->customer->id, 'purpose' => Payment::FOR_ORDER,
            'status' => PaymentStatus::Succeeded, 'amount_centimes' => (int) $this->order->total_centimes,
            'currency' => 'CDF', 'succeeded_at' => now(),
        ]);
    }

    /** @param  array<string, string|int>  $body */
    private function cancel(User $as, array $body): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($as)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$this->order->public_id}/cancel", $body);
    }

    #[Test]
    public function support_cancels_a_paid_order_the_restaurant_pays_and_the_customer_is_refunded(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->cancel($agent, ['reason_code' => 'item_unavailable', 'who_pays' => 'restaurant', 'note' => 'Out of chicken, restaurant agreed'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.refunded_automatically', true);

        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);
        Queue::assertPushed(RefundPayment::class);
        $charge = SettlementAdjustment::sole();
        $this->assertSame('restaurant', $charge->getAttribute('party_type'));
        $this->assertSame((int) $this->restaurant->id, (int) $charge->getAttribute('restaurant_id'));
        $this->assertSame(-1200000, (int) $charge->getAttribute('amount_minor'));
    }

    #[Test]
    public function the_driver_side_or_tastylife_can_pay_and_nothing_is_charged_for_tastylife(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'tastylife', 'note' => 'Goodwill after a long wait'])->assertOk();
        $this->assertSame(0, SettlementAdjustment::count());
    }

    #[Test]
    public function it_needs_a_note_a_known_reason_and_an_order_that_can_still_be_cancelled(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'tastylife', 'note' => 'x'])->assertStatus(422);
        $this->cancel($agent, ['reason_code' => 'late_order', 'who_pays' => 'tastylife', 'note' => 'Long enough'])->assertStatus(422);

        $this->order->forceFill(['status' => OrderStatus::Delivered])->save();
        $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'tastylife', 'note' => 'Long enough'])->assertStatus(422)
            ->assertJsonFragment(['This order can no longer be cancelled.']);
    }

    #[Test]
    public function above_the_support_limit_a_second_admin_with_finance_rights_approves(): void
    {
        config(['support.chat.refund_limit_minor' => ['CDF' => 500000]]);
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $asked = $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'restaurant', 'note' => 'Kitchen closed early'])->assertStatus(202)
            ->assertJsonPath('data.pending_approval', true);
        $this->assertSame(OrderStatus::Accepted, $this->order->fresh()->status, 'nothing happens until it is approved');
        $request = (string) $asked->json('data.request_id');

        // Only one waiting request per order.
        $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'restaurant', 'note' => 'Kitchen closed early'])->assertStatus(422);

        $marketing = User::factory()->adminWith(AdminRole::Marketing)->create();
        $this->cancel($marketing, ['reason_code' => 'operations', 'who_pays' => 'tastylife', 'note' => 'Long enough'])->assertForbidden();

        // Finance sees it waiting and approves; the asker could not approve their own.
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $this->actingAs($finance)->getJson('/api/v1/admin/cancel-requests')->assertOk()
            ->assertJsonPath('data.0.id', $request)->assertJsonPath('data.0.who_pays', 'restaurant');
        $this->actingAs($finance)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/cancel-requests/{$request}/approve")->assertOk();
        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);
        $this->assertSame('restaurant', SettlementAdjustment::sole()->getAttribute('party_type'));
        $this->actingAs($finance)->getJson('/api/v1/admin/cancel-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function finance_cancels_directly_and_may_reject_a_request_but_not_approve_its_own(): void
    {
        config(['support.chat.refund_limit_minor' => ['CDF' => 500000]]);
        $super = User::factory()->adminWith(AdminRole::SuperAdmin)->create();
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $request = (string) $this->cancel($agent, ['reason_code' => 'operations', 'who_pays' => 'tastylife', 'note' => 'Long enough'])->json('data.request_id');

        $this->actingAs($super)->postJson("/api/v1/admin/cancel-requests/{$request}/reject", ['note' => 'Customer was called'])->assertOk();
        $this->assertSame(OrderStatus::Accepted, $this->order->fresh()->status);

        $this->cancel($super, ['reason_code' => 'operations', 'who_pays' => 'driver', 'note' => 'Driver went the wrong way'])->assertOk();
        $this->assertSame('driver', SettlementAdjustment::sole()->getAttribute('party_type'));
    }

    #[Test]
    public function part_of_an_order_goes_to_the_wallet_and_the_order_stays(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $this->cancel($agent, ['how_much' => 'part', 'amount_minor' => 300000, 'reason_code' => 'item_unavailable', 'who_pays' => 'restaurant', 'note' => 'Fries were missing from the bag'])
            ->assertOk()->assertJsonPath('data.refunded_minor', 300000)->assertJsonPath('data.refund_to', 'wallet');

        $this->assertSame(OrderStatus::Accepted, $this->order->fresh()->status, 'a part does not cancel the order');
        Queue::assertNotPushed(RefundPayment::class);
        $this->assertSame(300000, app(WalletLedger::class)->balanceFor((int) $this->customer->id));
        $this->assertSame(-300000, (int) SettlementAdjustment::sole()->getAttribute('amount_minor'));

        // Never more than the order, with what was already given back.
        $this->cancel($agent, ['how_much' => 'part', 'amount_minor' => 900001, 'reason_code' => 'item_unavailable', 'who_pays' => 'tastylife', 'note' => 'Trying to give too much'])
            ->assertUnprocessable();
        $this->cancel($agent, ['how_much' => 'part', 'reason_code' => 'item_unavailable', 'who_pays' => 'tastylife', 'note' => 'No amount given'])
            ->assertUnprocessable();

        // After delivery the reasons are about the food, not the kitchen; a
        // whole cancellation still takes only cancellation reasons.
        $this->cancel($agent, ['how_much' => 'part', 'amount_minor' => 100000, 'reason_code' => 'wrong_item', 'who_pays' => 'restaurant', 'note' => 'Chicken instead of beef'])
            ->assertOk();
        $this->cancel($agent, ['reason_code' => 'wrong_item', 'who_pays' => 'restaurant', 'note' => 'Not a cancellation reason'])
            ->assertUnprocessable();
    }

    #[Test]
    public function a_part_above_the_limit_waits_for_finance(): void
    {
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        config(['support.chat.refund_limit_minor' => ['CDF' => 100000]]);

        $id = $this->cancel($agent, ['how_much' => 'part', 'amount_minor' => 500000, 'reason_code' => 'item_unavailable', 'who_pays' => 'tastylife', 'note' => 'Half the order was cold'])
            ->assertStatus(202)->json('data.request_id');
        $this->assertSame(0, app(WalletLedger::class)->balanceFor((int) $this->customer->id));

        $finance = User::factory()->admin()->create();
        $this->forgetAuthenticatedUser();
        $this->actingAs($finance)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/cancel-requests/{$id}/approve")->assertOk();
        $this->assertSame(500000, app(WalletLedger::class)->balanceFor((int) $this->customer->id));
        $this->assertSame(OrderStatus::Accepted, $this->order->fresh()->status);
    }
}
