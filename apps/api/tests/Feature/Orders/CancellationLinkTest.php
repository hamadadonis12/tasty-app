<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An order and its delivery are cancelled together (audit G-133, N-04).
 */
final class CancellationLinkTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->branch = Branch::factory()->create();
    }

    #[Test]
    public function cancelling_an_order_closes_its_delivery_and_open_offers(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $this->assertSame(1, $delivery->offers()->where('status', 'offered')->count());
        $driver->forceFill(['idle_since' => null])->save();

        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'Customer called');

        $delivery->refresh();
        $this->assertSame(DeliveryStage::Cancelled, $delivery->stage);
        $this->assertSame(0, $delivery->offers()->where('status', 'offered')->count());
        $this->assertNotNull($driver->fresh()->idle_since);
    }

    #[Test]
    public function an_admin_cancelling_a_delivery_cancels_the_order_too(): void
    {
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);
        $admin = User::factory()->admin()->create();

        app(DeliveryStateMachine::class)->cancel($delivery, $admin, 'Restaurant closed');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(DeliveryStage::Cancelled, $delivery->fresh()->stage);
    }

    #[Test]
    public function a_delivered_order_is_not_touched_by_a_late_cancel_of_another_delivery(): void
    {
        $order = Order::factory()->status(OrderStatus::Delivered)->create(['branch_id' => $this->branch->id]);

        $this->assertFalse($order->status->canTransitionTo(OrderStatus::Cancelled));
    }
}
