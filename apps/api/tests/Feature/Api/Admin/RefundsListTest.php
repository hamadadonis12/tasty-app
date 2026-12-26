<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Accounts\AdminRole;
use App\Domain\Payments\PaymentStatus;
use App\Models\Order;
use App\Models\OrderCancelRequest;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Refunds page of the portal redesign: every refund in one list, with
 * who pays, where the money goes and the day's figures.
 */
final class RefundsListTest extends TestCase
{
    use RefreshDatabase;

    private function payment(Order $order, array $state): Payment
    {
        return Payment::factory()->create([
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'provider' => 'mpesa', 'purpose' => Payment::FOR_ORDER,
            'amount_centimes' => (int) $order->total_centimes, 'currency' => 'CDF', 'status' => PaymentStatus::Succeeded,
            'succeeded_at' => now()->subHour(), 'refund_required_at' => now()->subMinutes(30),
        ] + $state);
    }

    #[Test]
    public function it_lists_approval_provider_failed_and_refunded_with_who_pays(): void
    {
        $this->seedRoles();
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();

        $refunded = Order::factory()->create();
        $this->payment($refunded, ['refunded_at' => now()->subMinutes(5)]);
        SettlementAdjustment::create(['party_type' => 'restaurant', 'restaurant_id' => $refunded->branch->restaurant_id, 'currency' => 'CDF',
            'amount_minor' => -(int) $refunded->total_centimes, 'reason_code' => 'penalty', 'order_id' => $refunded->id, 'note' => 'x']);
        $this->payment(Order::factory()->create(), ['refund_requested_at' => now()->subMinutes(2)]);
        $this->payment(Order::factory()->create(), ['refund_failure_reason' => 'provider_refused']);
        $waiting = Order::factory()->create();
        OrderCancelRequest::create(['order_id' => $waiting->id, 'requested_by' => $agent->id, 'reason_code' => 'operations', 'who_pays' => 'tastylife',
            'note' => 'Kitchen closed', 'amount_minor' => 3_000_000, 'currency' => 'CDF']);

        $data = $this->actingAs($finance)->getJson('/api/v1/admin/refunds')->assertOk()->json('data');

        $this->assertSame(['all' => 4, 'approval' => 1, 'provider' => 1, 'failed' => 1, 'refunded' => 1, 'refused' => 0], $data['counts']);
        // Work waiting first.
        $this->assertContains($data['rows'][0]['status'], ['approval', 'failed']);
        $byStatus = collect($data['rows'])->keyBy('status');
        $this->assertSame('restaurant', $byStatus['refunded']['who_pays']);
        $this->assertTrue($byStatus['failed']['settle_by_hand']);
        $this->assertSame('mpesa', $byStatus['provider']['sent_to']);

        $this->assertSame(1, $data['summary']['waiting']['count']);
        $this->assertSame(1, $data['summary']['refunded_today']['count']);
        $this->assertSame(100, $data['summary']['restaurant_share_percent']);
        $this->assertSame(1, $data['summary']['failed']);

        $onlyRestaurant = $this->actingAs($finance)->getJson('/api/v1/admin/refunds?who_pays=restaurant')->assertOk()->json('data.counts.all');
        $this->assertSame(1, $onlyRestaurant);

        $csv = $this->actingAs($finance)->get('/api/v1/admin/refunds.csv')->assertOk()->streamedContent();
        $this->assertStringStartsWith('order,customer,reason', $csv);
        $this->assertSame(5, substr_count(trim($csv), "\n") + 1);

        $this->actingAs($agent)->getJson('/api/v1/admin/refunds')->assertForbidden();
    }
}
