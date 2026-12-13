<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Dispatch\StrandedDeliveries;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report R1, P3, bug 6 and R5.
 *
 * A ready order got no driver ("Drivers asked 0") because both online
 * drivers were tied to deliveries stuck "On the way" since 5 and 12
 * December, and nobody was told. Now a ready order with no driver and a
 * delivery that stopped moving go to a person; an order whose silent driver
 * never collected it goes back to dispatch; and an administrator can mark a
 * delivery delivered, with a reason, when the food did arrive.
 */
final class StrandedDeliveriesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create();
    }

    private function takenBy(Driver $driver, DeliveryStage ...$stages): Delivery
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->where('driver_id', $driver->id)->sole(), $driver);

        foreach ($stages as $stage) {
            $delivery = app(DeliveryStateMachine::class)->advance($delivery, $stage, $driver);
        }

        return $delivery;
    }

    #[Test]
    public function a_ready_order_with_no_driver_is_escalated_once_and_cleared_when_taken(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->assertNull($delivery->driver_id);

        Artisan::call('deliveries:escalate');
        $this->assertNull($delivery->fresh()->escalated_at, 'Not before the wait is over.');

        $this->travel((int) config('dispatch.no_driver_alert_minutes') + 1)->minutes();
        Artisan::call('deliveries:escalate');

        $fresh = $delivery->fresh();
        $this->assertNotNull($fresh->escalated_at);
        $this->assertSame(StrandedDeliveries::NO_DRIVER, $fresh->escalation_reason);
        $this->assertSame(1, AuditLog::where('action', 'delivery.escalated')->count());

        // Once only.
        Artisan::call('deliveries:escalate');
        $this->assertSame(1, AuditLog::where('action', 'delivery.escalated')->count());

        // A driver turns up and takes it: no longer waiting on anyone.
        $driver = Driver::factory()->readyInGombe()->create();
        app(DispatchService::class)->redispatch($fresh);
        app(OfferAcceptance::class)->accept($fresh->offers()->where('driver_id', $driver->id)->sole(), $driver);
        $this->assertNull($delivery->fresh()->escalated_at);

        // The admin console lists it under "Needs help" while escalated.
        $this->assertNull($delivery->fresh()->escalation_reason);
    }

    #[Test]
    public function a_silent_driver_who_never_collected_the_food_is_freed_and_the_order_goes_back_to_dispatch(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->takenBy($driver, DeliveryStage::ToRestaurant);

        $this->travel((int) config('dispatch.stuck_alert_minutes') + 5)->minutes();
        Artisan::call('deliveries:escalate');

        $this->assertSame(DeliveryStage::Reassigned, $delivery->fresh()->stage);
        $replacement = Delivery::where('order_id', $delivery->order_id)->latest('id')->first();
        $this->assertNotSame($delivery->id, $replacement->id);
        $this->assertSame(DeliveryStage::OfferPending, $replacement->stage);
        $this->assertSame('system', $delivery->events()->where('to_stage', 'reassigned')->value('actor_type'));
        $this->assertSame(0, $driver->fresh()->liveDeliveries()->count());
    }

    #[Test]
    public function a_delivery_stuck_with_the_food_is_escalated_and_an_admin_can_mark_it_delivered_with_a_reason(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->takenBy($driver, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp, DeliveryStage::ToCustomer);

        $this->travel((int) config('dispatch.stuck_alert_minutes') + 5)->minutes();
        Artisan::call('deliveries:escalate');

        $fresh = $delivery->fresh();
        $this->assertSame(DeliveryStage::ToCustomer, $fresh->stage, 'Food in a bag is never taken back automatically.');
        $this->assertSame(StrandedDeliveries::STUCK_WITH_FOOD, $fresh->escalation_reason);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->getJson('/api/v1/admin/deliveries?needs_help=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $delivery->public_id)
            ->assertJsonPath('data.0.escalation_reason', 'stuck_with_food')
            ->assertJsonPath('data.0.can_mark_delivered', true);

        // A reason is required.
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/mark-delivered", ['reason' => ''])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/mark-delivered", ['reason' => 'Customer confirmed by phone'])
            ->assertOk()
            ->assertJsonPath('data.stage', 'delivered')
            ->assertJsonPath('data.completed_by_operations', true)
            ->assertJsonPath('data.escalated_at', null);

        $done = $delivery->fresh();
        $this->assertSame(DeliveryStage::Delivered, $done->stage);
        $this->assertSame(OrderStatus::Delivered, $done->order->fresh()->status);
        // In the audit trail and the delivery's history, with the reason.
        $audit = AuditLog::where('action', 'delivery.marked_delivered')->sole();
        $this->assertSame('Customer confirmed by phone', $audit->reason);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('Customer confirmed by phone', $done->events()->where('to_stage', 'delivered')->value('reason'));
        // A cash order: the money is with the driver, as at a normal handover.
        $this->assertSame($driver->id, $done->order->fresh()->cash_collected_by_driver_id);
    }

    #[Test]
    public function mark_delivered_is_refused_before_the_food_is_collected(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = $this->takenBy($driver, DeliveryStage::ToRestaurant);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/mark-delivered", ['reason' => 'Says it arrived'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->assertSame(DeliveryStage::ToRestaurant, $delivery->fresh()->stage);
    }
}
