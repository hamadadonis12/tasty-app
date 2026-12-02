<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Support finding any order (audit NF-135).
 */
final class OrderSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create(['name' => 'Grace Ops']);
    }

    #[Test]
    public function support_finds_an_order_by_reference(): void
    {
        $order = Order::factory()->create();
        Order::factory()->count(2)->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q='.urlencode(substr($order->reference, 0, 8)))
            ->assertOk()
            ->assertJsonPath('data.0.id', $order->public_id)
            ->assertJsonPath('data.0.reference', $order->reference);
    }

    #[Test]
    public function support_finds_an_order_by_customer_phone_written_as_people_write_it(): void
    {
        $customer = Customer::factory()->create(['phone' => '+243891234567', 'name' => 'Didier M']);
        $order = Order::factory()->create(['customer_id' => $customer->id]);
        Order::factory()->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q='.urlencode('089 123 4567'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $order->public_id);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q=didier')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_name', 'Didier M');
    }

    #[Test]
    public function the_detail_says_who_cancelled_and_why(): void
    {
        $order = Order::factory()->create([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => 'Out of chicken',
        ]);
        OrderEvent::create([
            'order_id' => $order->id,
            'from_status' => 'placed',
            'to_status' => 'cancelled',
            'actor_type' => 'user',
            'actor_id' => $this->admin->id,
            'reason' => 'Out of chicken',
            'occurred_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->getJson("/api/v1/admin/orders/{$order->public_id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Out of chicken')
            ->assertJsonPath('data.events.0.by_name', 'Grace Ops')
            ->assertJsonStructure(['data' => ['items', 'customer' => ['name', 'phone'], 'delivery_area', 'payment_state', 'deliveries']]);
    }

    #[Test]
    public function people_without_the_permission_cannot_search(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/admin/orders')
            ->assertForbidden();
    }

    #[Test]
    public function a_wildcard_is_searched_for_literally(): void
    {
        Order::factory()->count(2)->create();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders?q=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
