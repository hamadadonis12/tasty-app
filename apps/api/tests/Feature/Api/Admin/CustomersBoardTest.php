<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Customers as the portal redesign draws them: groups, tags, one opened. */
final class CustomersBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_counts_the_groups_lists_the_short_ones_and_opens_one_customer(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $vip = Customer::factory()->create(['name' => 'Ruth Mbuyi', 'phone' => '+243829999021']);
        Order::factory()->count(20)->status(OrderStatus::Delivered)->create(['customer_id' => $vip->id, 'total_centimes' => 5_000_000, 'placed_at' => now()->subDays(20)]);
        $watch = Customer::factory()->create(['name' => 'Kevin L.']);
        foreach (range(1, 3) as $i) {
            $order = Order::factory()->status(OrderStatus::Cancelled)->create(['customer_id' => $watch->id, 'placed_at' => now()->subDays(2)]);
            Payment::factory()->create(['order_id' => $order->id, 'refund_required_at' => now()->subDay(), 'refunded_at' => now()]);
        }
        $blockedUser = User::factory()->create();
        $blockedUser->forceFill(['suspended_at' => now()])->save();
        Customer::factory()->create(['name' => 'Blocked One', 'user_id' => $blockedUser->id]);

        $data = $this->actingAs($admin)->getJson('/api/v1/admin/customers/board')->assertOk()->json('data');
        // It opens on the customers who ordered last, a short list only.
        $this->assertFalse($data['needs_search']);
        $this->assertSame(['Kevin L.', 'Ruth Mbuyi'], array_column($data['rows'], 'name'));
        $this->assertLessThanOrEqual(20, count($data['rows']));
        $this->assertSame(1, $data['counts']['vip']);
        $this->assertSame(1, $data['counts']['watch']);
        $this->assertSame(1, $data['counts']['blocked']);
        $this->assertSame(1, $data['counts']['week']);

        $vipRows = $this->actingAs($admin)->getJson('/api/v1/admin/customers/board?view=vip&selected='.$vip->public_id)->assertOk()->json('data');
        $this->assertSame('Ruth Mbuyi', $vipRows['rows'][0]['name']);
        $this->assertSame('vip', $vipRows['rows'][0]['tag']);
        $this->assertSame(100_000_000, $vipRows['rows'][0]['spent_minor']);
        $this->assertStringNotContainsString('999', (string) $vipRows['rows'][0]['phone']);
        $this->assertCount(3, $vipRows['selected']['last_orders']);

        $watchRows = $this->actingAs($admin)->getJson('/api/v1/admin/customers/board?view=watch')->json('data.rows');
        $this->assertSame('watch', $watchRows[0]['tag']);
        $this->assertSame(3, $watchRows[0]['refunds_30_days']);

        $this->assertSame('blocked', $this->actingAs($admin)->getJson('/api/v1/admin/customers/board?view=blocked')->json('data.rows.0.tag'));
        $this->assertSame('Kevin L.', $this->actingAs($admin)->getJson('/api/v1/admin/customers/board?q=Kevin')->json('data.rows.0.name'));
    }
}
