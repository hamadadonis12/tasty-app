<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Domain\Payments\PaymentStatus;
use App\Models\Delivery;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Dispute;
use App\Models\HandoverCode;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The staging test report's findings on refunds, disputes and what each
 * side is shown about them (QA D1, D7, D8, D9, D10, D11, D12, R3, Q3).
 */
final class MoneyQaFindingsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A customer's report on an order, with words. */
    private function report(Order $order, string $reason = 'missing_items', string $words = '1 × Fanta'): string
    {
        $this->forgetAuthenticatedUser();

        return (string) $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => $reason, 'description' => $words,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $body */
    private function decide(string $dispute, array $body): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$dispute}/status", $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function refund(string $dispute, int $amount): TestResponse
    {
        return $this->decide($dispute, ['status' => 'resolved', 'resolution_code' => 'refund_customer', 'resolution_amount_minor' => $amount, 'note' => 'Agreed']);
    }

    private function paid(Order $order, array $more = []): Payment
    {
        return Payment::create($more + ['order_id' => $order->id, 'customer_id' => $this->customer->id, 'provider' => 'demo', 'method' => 'mpesa', 'payer_last4' => '0001',
            'amount_centimes' => $order->total_centimes, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded, 'succeeded_at' => now()]);
    }

    #[Test]
    public function refunds_on_one_order_never_add_up_past_what_it_cost(): void
    {
        // QA D1: 5 000 FC on one complaint, then 21 000 FC on a second, on a
        // 24 585 FC order gave 26 000 FC back.
        $order = $this->deliveredOrder(['subtotal_centimes' => 2308500, 'delivery_fee_centimes' => 150000, 'total_centimes' => 2458500]);

        $first = $this->report($order);
        $this->refund($first, 500000)->assertOk();

        $second = $this->report($order, 'not_delivered', 'The driver never came to the door');
        $this->refund($second, 2100000)->assertStatus(422)
            ->assertJsonPath('error.details.refundable_minor', 1958500);
        $this->assertSame('open', Dispute::where('public_id', $second)->value('status'));
        $this->assertSame(1, SettlementAdjustment::where('reason_code', 'dispute_refund')->count());

        // Support sees the first refund, what is left, and that it is a
        // second complaint on the order (QA D7).
        $shown = $this->actingAs($this->admin)->getJson("/api/v1/admin/disputes/{$second}")->assertOk()->json('data');
        $this->assertTrue($shown['repeat_complaint']);
        $this->assertSame(500000, $shown['given_back_minor']);
        $this->assertSame(1958500, $shown['refundable_minor']);
        $this->assertSame([$first], array_column($shown['other_disputes'], 'id'));
        $this->assertSame(500000, $shown['other_disputes'][0]['resolution_amount_minor']);
        $this->assertSame('cash', $shown['payment_method']);

        // What is left can still be given back; then nothing more.
        $this->refund($second, 1958500)->assertOk();
        $third = $this->report($order, 'quality', 'Cold');
        $this->refund($third, 100)->assertStatus(422)->assertJsonPath('error.details.refundable_minor', 0);
    }

    #[Test]
    public function a_payment_already_given_back_in_full_leaves_nothing_to_refund(): void
    {
        $order = $this->deliveredOrder(['payment_method' => 'mpesa']);
        $this->paid($order, ['refund_required_at' => now(), 'refund_requested_at' => now()]);

        $dispute = $this->report($order);
        $this->refund($dispute, 100000)->assertStatus(422)->assertJsonPath('error.details.refundable_minor', 0);
    }

    #[Test]
    public function a_second_report_on_one_order_is_never_settled_automatically(): void
    {
        $order = $this->deliveredOrder();
        $first = $this->report($order);
        $this->decide($first, ['status' => 'rejected', 'note' => 'Driver confirmed the handover with the code'])->assertOk();

        $this->report($order, 'missing_items', '1 × Fanta, still missing');

        $this->assertSame('repeat_on_order', Dispute::query()->latest('id')->firstOrFail()->auto_decision['stopped_by']);
    }

    #[Test]
    public function every_report_says_what_happened(): void
    {
        // QA D7 (customer) and D11 (restaurant).
        $order = $this->deliveredOrder();

        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", ['reason_code' => 'not_delivered'], ['Idempotency-Key' => 'c-1'])
            ->assertStatus(422)->assertJsonValidationErrors('description', 'error.details');
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", ['reason_code' => 'not_delivered', 'description' => '   '], ['Idempotency-Key' => 'c-2'])
            ->assertStatus(422);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes", ['reason_code' => 'commission_incorrect', 'description' => ''], ['Idempotency-Key' => 'o-1'])
            ->assertStatus(422);
        $this->assertSame(0, Dispute::count());
    }

    #[Test]
    public function a_dispute_is_rejected_only_with_a_reason(): void
    {
        // QA D12.
        $order = $this->deliveredOrder();
        $this->forgetAuthenticatedUser();
        $dispute = (string) $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes", [
            'reason_code' => 'commission_incorrect', 'description' => 'Charged 20% instead of 15%',
        ], ['Idempotency-Key' => 'o-1'])->assertCreated()->json('data.id');

        $this->decide($dispute, ['status' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('note', 'error.details');
        $this->decide($dispute, ['status' => 'rejected', 'note' => ' '])->assertStatus(422);
        $this->assertSame('open', Dispute::firstOrFail()->status);

        $this->decide($dispute, ['status' => 'rejected', 'note' => 'The 15% rule was in force'])->assertOk();
    }

    #[Test]
    public function the_admin_order_shows_when_the_handover_code_was_confirmed(): void
    {
        // QA D7: "Never arrived" after the driver entered the customer's code.
        $order = $this->deliveredOrder();
        $delivery = Delivery::where('order_id', $order->id)->firstOrFail();
        HandoverCode::factory()->create(['delivery_id' => $delivery->id, 'verified_at' => now()->subMinutes(5)]);

        $this->actingAs($this->admin)->getJson("/api/v1/admin/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.deliveries.0.code_confirmed_at', now()->subMinutes(5)->toAtomString());
    }

    #[Test]
    public function a_cash_payer_is_told_how_much_comes_back_how_and_by_when(): void
    {
        // QA D8: "A refund was agreed", with no amount and no word on how a
        // cash payer gets it; the order still showed the full amount.
        $order = $this->deliveredOrder();
        $dispute = $this->report($order);
        $this->refund($dispute, 500000)->assertOk();

        $this->forgetAuthenticatedUser();
        $case = $this->actingAs($this->customerUser())->getJson("/api/v1/customer/disputes/{$dispute}")->assertOk()->json('data.refund');
        $this->assertSame(500000, $case['amount_minor']);
        $this->assertSame('support_pays', $case['route']);
        $this->assertSame(now()->addDays(2)->toIso8601String(), $case['expected_by']);

        $refunds = $this->actingAs($this->customerUser())->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()->json('data.refunds');
        $this->assertCount(1, $refunds);
        $this->assertSame(500000, $refunds[0]['amount_centimes']);
        $this->assertSame('support_pays', $refunds[0]['route']);
    }

    #[Test]
    public function a_mobile_money_payer_is_refunded_to_their_account(): void
    {
        $order = $this->deliveredOrder(['payment_method' => 'mpesa']);
        $this->paid($order);
        $dispute = $this->report($order);
        $this->refund($dispute, 300000)->assertOk();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/disputes')->assertOk()
            ->assertJsonPath('data.0.refund.route', 'mobile_money')
            ->assertJsonPath('data.0.refund.amount_minor', 300000)
            ->assertJsonPath('data.0.refund.expected_by', now()->addDays(3)->toIso8601String());
    }

    #[Test]
    public function the_restaurant_order_page_shows_refunds_disputes_and_who_paid_the_discount(): void
    {
        // QA R3: Subtotal 25 650 + delivery 1 500 = total 24 585 with no
        // discount line; TastyLife paid a 2 565 FC voucher.
        $order = $this->deliveredOrder([
            'subtotal_centimes' => 2565000, 'delivery_fee_centimes' => 150000, 'discount_centimes' => 256500,
            'code_discount_centimes' => 256500, 'total_centimes' => 2458500,
        ]);
        DiscountRedemption::factory()->create([
            'discount_code_id' => DiscountCode::factory()->create()->id, 'customer_id' => $this->customer->id,
            'order_id' => $order->id, 'amount_minor' => 256500, 'status' => 'applied', 'restaurant_share_minor' => 0,
        ]);

        // QA D10: a refund charged to the restaurant, and QA D11: an open
        // dispute of its own to add notes to.
        $this->refund($this->report($order), 500000)->assertOk();
        $this->forgetAuthenticatedUser();
        $mine = (string) $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes", [
            'reason_code' => 'customer_claim_unfair', 'description' => 'The driver handed it over with the code',
        ], ['Idempotency-Key' => 'o-1'])->assertCreated()->json('data.id');

        $page = $this->actingAs($this->owner)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk()->json('data');
        $this->assertSame(['total_centimes' => 256500, 'offer_centimes' => 0, 'code_centimes' => 256500, 'points_centimes' => 0, 'plus_centimes' => 0, 'voucher_centimes' => 0,
            'restaurant_pays_centimes' => 0, 'tastylife_pays_centimes' => 256500], $page['discount']);
        $this->assertSame(500000, $page['refunds'][0]['amount_centimes']);
        $this->assertTrue($page['refunds'][0]['charged_to_restaurant']);
        $this->assertSame(['resolved', 'open'], array_column($page['disputes'], 'status'));
        $this->assertSame($mine, $page['disputes'][1]['id']);

        // A second one is refused; a note on the open one is taken.
        $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes", [
            'reason_code' => 'other', 'description' => 'More details',
        ], ['Idempotency-Key' => 'o-2'])->assertStatus(409);
        $this->actingAs($this->owner)->postJson("/api/v1/owner/disputes/{$mine}/comments", ['note' => 'Photo of the bag at the door attached to the chat'])
            ->assertCreated();
    }

    #[Test]
    public function a_restaurant_funded_voucher_is_the_restaurants_on_its_order_page(): void
    {
        $order = $this->deliveredOrder([
            'subtotal_centimes' => 1000000, 'delivery_fee_centimes' => 200000, 'discount_centimes' => 300000,
            'code_discount_centimes' => 200000, 'offer_discount_centimes' => 50000, 'total_centimes' => 900000,
        ]);
        DiscountRedemption::factory()->create([
            'discount_code_id' => DiscountCode::factory()->create()->id, 'customer_id' => $this->customer->id,
            'order_id' => $order->id, 'amount_minor' => 200000, 'status' => 'applied', 'restaurant_share_minor' => 100000,
        ]);

        $this->actingAs($this->owner)->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.discount.offer_centimes', 50000)
            ->assertJsonPath('data.discount.points_centimes', 50000)
            // The offer, and half the code.
            ->assertJsonPath('data.discount.restaurant_pays_centimes', 150000)
            ->assertJsonPath('data.discount.tastylife_pays_centimes', 150000);
    }

    #[Test]
    public function a_reported_review_shows_the_restaurants_own_stars(): void
    {
        // QA D9: rated 2 for the restaurant and 5 for the driver.
        $order = $this->deliveredOrder();
        OrderRating::factory()->create([
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'restaurant_id' => $this->restaurant->id, 'branch_id' => $this->branch->id,
            'restaurant_score' => 2, 'driver_score' => 5, 'comment' => 'Cold food', 'status' => 'published',
            'reported_at' => now(), 'report_reason' => 'abusive',
        ]);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/ratings?reported=1')->assertOk()
            ->assertJsonPath('data.0.restaurant_score', 2)
            ->assertJsonPath('data.0.driver_score', 5);
    }

    #[Test]
    public function the_data_download_shows_what_was_paid_with_the_tip(): void
    {
        // QA Q3: 24 585 FC shown, 25 585 FC paid with the tip.
        $this->deliveredOrder(['total_centimes' => 2458500, 'tip_centimes' => 100000, 'tip_source' => 'checkout']);

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/account/export')->assertOk()
            ->assertJsonPath('data.orders.0.total_centimes', 2458500)
            ->assertJsonPath('data.orders.0.tip_centimes', 100000)
            ->assertJsonPath('data.orders.0.amount_due_centimes', 2558500);
    }
}
