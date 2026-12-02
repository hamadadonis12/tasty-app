<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The queue of orders nobody is carrying.
 *
 * Dispatch does not run on its own when a kitchen marks an order ready, so
 * until an operator starts it the order sits finished on a counter with no
 * delivery row - which means the deliveries list cannot show it and nothing
 * in the platform says a customer is waiting. This endpoint is that queue, and
 * its sibling is the operator's way of clearing it.
 */
final class AwaitingDispatchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Branch $gombe;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $this->admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->gombe->id]);
        }

        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_ready_order_with_no_driver_appears_in_the_queue(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $order->reference)
            ->assertJsonPath('data.0.restaurant', 'Burger Lab')
            ->assertJsonPath('data.0.branch', 'Gombe');
    }

    #[Test]
    public function an_order_the_kitchen_is_still_cooking_does_not(): void
    {
        Order::factory()->create(['branch_id' => $this->gombe->id, 'status' => 'preparing']);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function an_order_that_already_has_a_delivery_leaves_the_queue(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        app(DispatchService::class)->dispatch($order);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function an_order_whose_delivery_was_cancelled_is_waiting_again(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        // A terminal delivery is not a delivery anybody is making. The order
        // is back on the counter, and an operator has to see that.
        $delivery->update(['stage' => DeliveryStage::Cancelled->value]);
        $order->update(['status' => 'ready']);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $order->reference);
    }

    #[Test]
    public function an_administrator_can_send_a_waiting_order_out(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(201);

        $this->assertGreaterThan(0, $response->json('data.offers'), 'Dispatch offered the order to nobody.');

        $this->assertDatabaseHas('deliveries', [
            'public_id' => $response->json('data.delivery_id'),
            'order_id' => $order->id,
        ]);

        // Recorded against the administrator who did it, like every other
        // intervention in this console.
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'order.dispatched',
            'actor_id' => $this->admin->id,
        ]);
    }

    #[Test]
    public function dispatching_twice_is_refused_rather_than_creating_a_second_delivery(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(201);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->assertSame(1, $order->deliveries()->count());
    }

    #[Test]
    public function an_order_the_kitchen_has_not_finished_cannot_be_dispatched(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id, 'status' => 'preparing']);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->assertSame(0, $order->deliveries()->count());
    }

    #[Test]
    public function dispatching_with_no_driver_available_says_so(): void
    {
        $this->driver->forceFill(['availability' => 'offline'])->save();
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        // Audit N-07: no "success" when nobody was asked.
        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(202)
            ->assertJsonPath('data.drivers_asked', 0);

        $this->assertSame(1, AuditLog::where('action', 'order.dispatch_no_driver')->count());
        $this->assertSame(0, AuditLog::where('action', 'order.dispatched')->count());
    }

    #[Test]
    public function a_reassigned_order_nobody_has_taken_is_back_in_the_queue(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);
        $this->assertSame('dispatched', $order->fresh()->status->value);

        app(DeliveryStateMachine::class)->reassign($delivery, $this->admin, 'Driver unreachable');

        // Audit NF-034: still "dispatched", but nobody is carrying it.
        $this->actingAs($this->admin)
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertOk()
            ->assertJsonPath('data.0.reference', $order->reference);

        // And the operator can send it out again from there.
        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertStatus(202);
    }

    #[Test]
    public function the_queue_and_the_button_are_closed_to_everyone_but_an_administrator(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        foreach ([User::factory()->owner()->create(), $this->driver->user] as $outsider) {
            $this->actingAs($outsider)
                ->getJson('/api/v1/admin/orders/awaiting-dispatch')
                ->assertStatus(403);

            $this->actingAs($outsider)
                ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
                ->assertStatus(403);
        }

        $this->assertSame(0, $order->deliveries()->count());
    }
}
