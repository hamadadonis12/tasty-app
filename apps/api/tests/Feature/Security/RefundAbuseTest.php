<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Application\Payments\PaymentService;
use App\Domain\Accounts\AdminRole;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\RefundPayment;
use App\Models\Dispute;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\OrderItem;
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
 * Security review, money: the same order made good twice, and refunds that
 * slipped past the support limit.
 */
final class RefundAbuseTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $customerLogin;

    private Order $order;

    private OrderItem $fries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->buildShop();
        $this->customerLogin = $this->customerUser();

        // A customer with a history, so the automatic rules would settle a
        // small missing item at once.
        $this->deliveredOrder();
        $this->deliveredOrder();
        $this->order = $this->deliveredOrder(['payment_method' => 'mpesa', 'delivered_at' => now()->subHour()]);
        $this->fries = OrderItem::factory()->create(['order_id' => $this->order->id, 'name' => 'Fries', 'unit_price_centimes' => 300000, 'quantity' => 2, 'line_total_centimes' => 600000]);
    }

    private function paid(): Payment
    {
        return Payment::factory()->create([
            'order_id' => $this->order->id, 'customer_id' => $this->customer->id, 'purpose' => Payment::FOR_ORDER,
            'status' => PaymentStatus::Succeeded, 'amount_centimes' => (int) $this->order->total_centimes,
            'currency' => 'CDF', 'succeeded_at' => now(),
        ]);
    }

    private function reportMissingFries(): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerLogin)->post("/api/v1/customer/orders/{$this->order->public_id}/disputes", [
            'reason_code' => 'missing_items',
            'description' => 'One portion was not in the bag',
            'items' => [['line_id' => $this->fries->public_id, 'quantity' => 1]],
        ], ['Accept' => 'application/json']);
    }

    private function supportRefund(User $agent): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($agent)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$this->order->public_id}/support-refund", ['reason' => 'Order arrived cold']);
    }

    #[Test]
    public function a_full_refund_still_waiting_to_be_sent_leaves_nothing_for_the_automatic_rules(): void
    {
        // The refund job has not run yet (or the provider is down and it is
        // being retried): the payment is flagged but not yet requested.
        Queue::fake();
        $payment = $this->paid();
        $this->supportRefund(User::factory()->admin()->create())->assertCreated();
        Queue::assertPushed(RefundPayment::class);
        $this->assertNotNull($payment->fresh()?->refund_required_at);
        $this->assertNull($payment->fresh()?->refund_requested_at);

        // A customer who has had everything back is not given points on top.
        $this->reportMissingFries()->assertCreated()
            ->assertJsonPath('data.result.outcome', 'case');
        $this->assertSame('over_the_limit', Dispute::query()->firstOrFail()->auto_decision['stopped_by']);
        $this->assertSame(0, LoyaltyEntry::query()->where('reason', 'compensation')->count());
        $this->assertSame(0, SettlementAdjustment::query()->count());

        // Nor can support agree a second refund on the report.
        $this->forgetAuthenticatedUser();
        $this->actingAs(User::factory()->admin()->create())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/disputes/'.Dispute::query()->value('public_id').'/status', [
                'status' => 'resolved', 'resolution_code' => 'refund_customer', 'resolution_amount_minor' => 300000, 'note' => 'Agreed',
            ])->assertStatus(422)->assertJsonPath('error.details.refundable_minor', 0);
    }

    #[Test]
    public function a_payment_given_up_on_and_refunded_late_does_not_count_against_the_order(): void
    {
        // Paid twice by mistake: the first payment succeeded after it was
        // given up on and is going back; the second paid the order.
        Payment::factory()->create([
            'order_id' => $this->order->id, 'customer_id' => $this->customer->id, 'purpose' => Payment::FOR_ORDER,
            'status' => PaymentStatus::Cancelled, 'amount_centimes' => (int) $this->order->total_centimes, 'currency' => 'CDF',
            'refund_required_at' => now(), 'late_succeeded_at' => now(),
        ]);
        $this->paid();

        $this->reportMissingFries()->assertCreated()->assertJsonPath('data.result.outcome', 'points');
    }

    #[Test]
    public function a_report_settled_in_points_rules_out_a_full_refund_from_the_chat(): void
    {
        Queue::fake();
        $payment = $this->paid();
        $this->reportMissingFries()->assertCreated()->assertJsonPath('data.result.outcome', 'points');

        // The whole payment as well as the points would be more than was paid.
        $this->supportRefund(User::factory()->admin()->create())->assertStatus(422)
            ->assertJsonPath('error.details.given_back_minor', 300000);
        $this->assertNull($payment->fresh()?->refund_required_at);
        Queue::assertNotPushed(RefundPayment::class);
    }

    #[Test]
    public function the_payment_service_refuses_it_too_on_the_locked_order(): void
    {
        // The check that holds when the chat's own check raced a settlement.
        Queue::fake();
        $payment = $this->paid();
        $this->reportMissingFries()->assertCreated()->assertJsonPath('data.result.outcome', 'points');

        try {
            app(PaymentService::class)->refundForSupport($this->order, User::factory()->admin()->create()->id, 'Order arrived cold');
            $this->fail('A full refund on top of points was taken.');
        } catch (DomainException $e) {
            $this->assertSame(300000, $e->details['given_back_minor']);
        }

        $this->assertNull($payment->fresh()?->refund_required_at);
    }

    #[Test]
    public function a_support_agent_settles_a_report_only_up_to_the_support_limit(): void
    {
        config(['support.chat.refund_limit_minor' => ['CDF' => 400_000, 'USD' => 1_000]]);
        $order = $this->deliveredOrder(['delivered_at' => now()->subMinutes(10)]);
        $this->forgetAuthenticatedUser();
        $dispute = (string) $this->actingAs($this->customerLogin)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'not_delivered', 'description' => 'The driver never came to the door',
        ])->assertCreated()->json('data.id');

        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        $resolve = function (User $who, string $code, int $amount) use ($dispute): TestResponse {
            $this->forgetAuthenticatedUser();

            return $this->actingAs($who)->withHeader('Idempotency-Key', (string) Str::uuid())
                ->postJson("/api/v1/admin/disputes/{$dispute}/status", [
                    'status' => 'resolved', 'resolution_code' => $code, 'resolution_amount_minor' => $amount, 'note' => 'Agreed',
                ]);
        };

        // Above the limit: refused, for the customer and for the restaurant alike.
        $resolve($agent, 'refund_customer', 1_200_000)->assertStatus(422)->assertJsonPath('error.details.limit_minor', 400_000);
        $resolve($agent, 'credit_restaurant', 1_200_000)->assertStatus(422);
        $this->assertSame('open', Dispute::query()->where('public_id', $dispute)->value('status'));
        $this->assertSame(0, SettlementAdjustment::query()->count());

        // Finance may; and within the limit the agent may.
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $resolve($finance, 'refund_customer', 1_200_000)->assertOk()->assertJsonPath('data.status', 'resolved');
    }

    #[Test]
    public function a_cancelled_order_has_nothing_left_to_refund_on_a_report(): void
    {
        // A cash order cancelled before anyone paid: a report on it used to
        // be settled as a refund support then sent by mobile money.
        $order = $this->deliveredOrder(['status' => 'cancelled', 'cancelled_at' => now()->subMinutes(10), 'delivered_at' => null]);
        $this->forgetAuthenticatedUser();
        $dispute = (string) $this->actingAs($this->customerLogin)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'not_delivered', 'description' => 'It was cancelled and I want my money',
        ])->assertCreated()->json('data.id');

        $this->forgetAuthenticatedUser();
        $this->actingAs(User::factory()->admin()->create())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/disputes/{$dispute}/status", [
                'status' => 'resolved', 'resolution_code' => 'refund_customer', 'resolution_amount_minor' => 100_000, 'note' => 'Agreed',
            ])->assertStatus(422)->assertJsonPath('error.details.refundable_minor', 0);
        $this->assertSame(0, SettlementAdjustment::query()->count());
        $this->assertSame('open', Dispute::query()->where('public_id', $dispute)->value('status'));
    }

    #[Test]
    public function within_the_limit_a_support_agent_still_settles_a_report(): void
    {
        config(['support.chat.refund_limit_minor' => ['CDF' => 400_000, 'USD' => 1_000]]);
        $order = $this->deliveredOrder(['delivered_at' => now()->subMinutes(10)]);
        $this->forgetAuthenticatedUser();
        $dispute = (string) $this->actingAs($this->customerLogin)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'not_delivered', 'description' => 'The driver never came to the door',
        ])->assertCreated()->json('data.id');

        $this->forgetAuthenticatedUser();
        $this->actingAs(User::factory()->adminWith(AdminRole::SupportAgent)->create())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/disputes/{$dispute}/status", [
                'status' => 'resolved', 'resolution_code' => 'refund_customer', 'resolution_amount_minor' => 400_000, 'note' => 'Agreed',
            ])->assertOk();
    }
}
