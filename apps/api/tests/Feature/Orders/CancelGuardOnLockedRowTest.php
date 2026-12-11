<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferSweeper;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Review F3: every cancel path checks its rule on the locked order.
 *
 * Each test lets the caller read the order, then changes the row the way a
 * concurrent request would (the restaurant accepts, the driver picks up, a
 * payment lands, a driver accepts) before the cancel takes its lock. Before
 * the fix the rule was checked only on the stale copy, so every one of these
 * cancelled an order it should have left alone.
 */
final class CancelGuardOnLockedRowTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create(['restaurant_id' => Restaurant::factory()->create()->id]);
    }

    /**
     * Run $change once, right after the first time this order is read: the
     * caller holds a stale copy, the database has moved on.
     */
    private function changeAfterFirstRead(Order $order, Closure $change, ?string $insideMethod = null): void
    {
        $done = false;
        Order::retrieved(function (Order $read) use ($order, $change, $insideMethod, &$done): void {
            if ($done || $read->getKey() !== $order->getKey()) {
                return;
            }
            if ($insideMethod !== null && ! in_array($insideMethod, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
                return;
            }
            $done = true;
            $change();
        });
    }

    #[Test]
    public function review_f3_a_customer_cannot_cancel_an_order_the_restaurant_accepted_after_the_read(): void
    {
        $user = User::factory()->create();
        $customer = Customer::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $customer->id]);

        $this->changeAfterFirstRead($order, fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'accepted']));

        $this->actingAs($user)
            ->postJson("/api/v1/customer/orders/{$order->public_id}/cancel", [])
            ->assertStatus(409)
            ->assertJsonPath('error.details.hint', 'restaurant_already_accepted');

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    #[Test]
    public function review_f3_a_restaurant_cannot_cancel_an_order_the_driver_picked_up_after_the_read(): void
    {
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $this->branch->restaurant_id, 'user_id' => $owner->id]);
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'status' => OrderStatus::Dispatched]);

        $this->changeAfterFirstRead($order, fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'picked_up']));

        $this->actingAs($owner)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'cancelled', 'reason_code' => 'too_busy'])
            ->assertStatus(409);

        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
    }

    #[Test]
    public function review_f3_the_not_accepted_in_time_job_leaves_an_order_accepted_after_its_select(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'placed_at' => now()->subHour()]);

        $this->changeAfterFirstRead($order, fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'accepted', 'accepted_at' => now()]));

        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    #[Test]
    public function review_f3_the_unpaid_expiry_leaves_an_order_paid_after_its_select(): void
    {
        $order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'payment_method' => 'mpesa',
            'payment_due_at' => now()->subMinute(),
        ]);

        // The provider's success callback releases the order in between.
        $this->changeAfterFirstRead($order, fn () => DB::table('orders')->where('id', $order->id)->update(['paid_at' => now()]));

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
    }

    #[Test]
    public function review_f3_the_no_driver_cancel_leaves_an_order_a_driver_accepted_after_the_select(): void
    {
        config(['dispatch.starved_cancel_after_minutes' => 45]);
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        // Not online, so the sweep has nobody to offer it to first.
        $driver = Driver::factory()->create();
        $this->travel(46)->minutes();

        // The sweeper read the order; a driver accepts before the lock.
        $this->changeAfterFirstRead($order, function () use ($order, $delivery, $driver): void {
            DB::table('deliveries')->where('id', $delivery->id)->update(['driver_id' => $driver->id, 'stage' => DeliveryStage::Assigned->value]);
            DB::table('orders')->where('id', $order->id)->update(['status' => 'dispatched']);
        }, insideMethod: 'cancelLongStarved');

        app(OfferSweeper::class)->sweep();

        $this->assertSame(OrderStatus::Dispatched, $order->fresh()->status);
        $this->assertSame(DeliveryStage::Assigned, Delivery::query()->findOrFail($delivery->id)->stage);
    }

    #[Test]
    public function review_f3_without_a_race_every_path_still_cancels(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'placed_at' => now()->subHour()]);
        $unpaid = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'payment_method' => 'mpesa',
            'payment_due_at' => now()->subMinute(),
        ]);

        $this->artisan('orders:cancel-unaccepted')->assertSuccessful();
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $unpaid->fresh()->status);
    }
}
