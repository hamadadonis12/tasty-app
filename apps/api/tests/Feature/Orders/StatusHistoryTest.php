<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Orders\OrderStateMachine;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The time of each step on the customer's order, for the tracking timeline
 * (HungerStation plan T2): `status_history: [{status, at}]`.
 */
final class StatusHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);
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

    private function place(string $placedAt = '2026-12-11T09:00:00+00:00'): string
    {
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
        ])->assertOk()->json('data');

        return (string) $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
            ])
            ->assertCreated()
            // Placed: one step, already on the answer to the order.
            ->assertJsonPath('data.status_history', [['status' => 'placed', 'at' => $placedAt]])
            ->json('data.id');
    }

    private function moveTo(string $orderId, OrderStatus $status, string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'UTC'));
        app(OrderStateMachine::class)->transition(Order::where('public_id', $orderId)->firstOrFail(), $status);
    }

    #[Test]
    public function every_step_carries_the_time_it_happened_in_order(): void
    {
        $id = $this->place();
        $this->moveTo($id, OrderStatus::Accepted, '2026-12-11 09:02:00');
        $this->moveTo($id, OrderStatus::Preparing, '2026-12-11 09:03:00');
        $this->moveTo($id, OrderStatus::Ready, '2026-12-11 09:20:00');
        $this->moveTo($id, OrderStatus::Dispatched, '2026-12-11 09:21:00');
        $this->moveTo($id, OrderStatus::PickedUp, '2026-12-11 09:30:00');
        $this->moveTo($id, OrderStatus::Delivered, '2026-12-11 09:45:00');

        $expected = [
            ['status' => 'placed', 'at' => '2026-12-11T09:00:00+00:00'],
            ['status' => 'accepted', 'at' => '2026-12-11T09:02:00+00:00'],
            ['status' => 'preparing', 'at' => '2026-12-11T09:03:00+00:00'],
            ['status' => 'ready', 'at' => '2026-12-11T09:20:00+00:00'],
            ['status' => 'dispatched', 'at' => '2026-12-11T09:21:00+00:00'],
            ['status' => 'picked_up', 'at' => '2026-12-11T09:30:00+00:00'],
            ['status' => 'delivered', 'at' => '2026-12-11T09:45:00+00:00'],
        ];

        // The order, the history list and tracking all carry it.
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/'.$id)
            ->assertOk()->assertJsonPath('data.status_history', $expected);
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders')
            ->assertOk()->assertJsonPath('data.0.status_history', $expected);
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/'.$id.'/tracking')
            ->assertOk()->assertJsonPath('data.order.status_history', $expected);
    }

    #[Test]
    public function an_active_order_shows_the_steps_so_far_and_a_cancellation_ends_it(): void
    {
        $id = $this->place();
        $this->moveTo($id, OrderStatus::Cancelled, '2026-12-11 09:01:30');

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/'.$id)
            ->assertOk()
            ->assertJsonPath('data.status_history', [
                ['status' => 'placed', 'at' => '2026-12-11T09:00:00+00:00'],
                ['status' => 'cancelled', 'at' => '2026-12-11T09:01:30+00:00'],
            ]);

        Carbon::setTestNow(Carbon::parse('2026-12-11 09:10:00', 'UTC'));
        $second = (string) $this->place('2026-12-11T09:10:00+00:00');
        $this->moveTo($second, OrderStatus::Accepted, '2026-12-11 09:12:00');

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/orders/active')
            ->assertOk()
            ->assertJsonPath('data.status_history', [
                ['status' => 'placed', 'at' => '2026-12-11T09:10:00+00:00'],
                ['status' => 'accepted', 'at' => '2026-12-11T09:12:00+00:00'],
            ])
            ->assertJsonPath('meta.orders.0.status_history.1.status', 'accepted');
    }

    #[Test]
    public function an_order_with_no_history_rows_uses_its_own_timestamps(): void
    {
        // Made before the history existed, or by hand: only the columns.
        $order = Order::factory()->create([
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'status' => OrderStatus::Delivered,
            'placed_at' => Carbon::parse('2026-12-10 12:00:00', 'UTC'),
            'accepted_at' => Carbon::parse('2026-12-10 12:03:00', 'UTC'),
            'ready_at' => Carbon::parse('2026-12-10 12:20:00', 'UTC'),
            'delivered_at' => Carbon::parse('2026-12-10 12:50:00', 'UTC'),
        ]);

        $this->assertSame([
            ['status' => 'placed', 'at' => '2026-12-10T12:00:00+00:00'],
            ['status' => 'accepted', 'at' => '2026-12-10T12:03:00+00:00'],
            ['status' => 'ready', 'at' => '2026-12-10T12:20:00+00:00'],
            ['status' => 'delivered', 'at' => '2026-12-10T12:50:00+00:00'],
        ], CustomerOrderResource::statusHistory($order->fresh() ?? $order));
    }
}
