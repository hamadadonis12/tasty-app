<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Orders\OrderStateMachine;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private OrderStateMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->machine = app(OrderStateMachine::class);
    }

    #[Test]
    public function the_happy_path_runs_from_placed_to_delivered(): void
    {
        $order = Order::factory()->create();

        foreach ([
            OrderStatus::Accepted,
            OrderStatus::Preparing,
            OrderStatus::Ready,
            OrderStatus::Dispatched,
            OrderStatus::PickedUp,
            OrderStatus::Delivered,
        ] as $stage) {
            $order = $this->machine->transition($order, $stage);
            $this->assertSame($stage, $order->status);
        }

        $this->assertNotNull($order->accepted_at);
        $this->assertNotNull($order->ready_at);
        $this->assertNotNull($order->delivered_at);
    }

    #[Test]
    public function every_accepted_move_records_an_event(): void
    {
        $order = Order::factory()->create();

        $this->machine->transition($order, OrderStatus::Accepted);
        $this->machine->transition($order->fresh(), OrderStatus::Preparing);

        $events = OrderEvent::where('order_id', $order->id)->orderBy('id')->get();

        $this->assertCount(2, $events);
        $this->assertSame('placed', $events[0]->from_status);
        $this->assertSame('accepted', $events[0]->to_status);
        $this->assertSame('preparing', $events[1]->to_status);
    }

    #[Test]
    public function an_illegal_transition_is_refused_and_says_what_was_allowed(): void
    {
        $order = Order::factory()->create();

        try {
            $this->machine->transition($order, OrderStatus::Delivered);
            $this->fail('A placed order must not jump straight to delivered.');
        } catch (DomainException $e) {
            $this->assertSame('INVALID_STAGE_TRANSITION', $e->errorCode->value);
            $this->assertSame('placed', $e->details['from']);
            $this->assertSame('delivered', $e->details['to']);
            // The client is told what it could have done, rather than just no.
            $this->assertSame(['accepted', 'cancelled'], $e->details['allowed']);
        }

        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
        $this->assertSame(0, OrderEvent::where('order_id', $order->id)->count());
    }

    #[Test]
    public function a_delivered_order_is_final(): void
    {
        $order = Order::factory()->status(OrderStatus::PickedUp)->create();
        $order = $this->machine->transition($order, OrderStatus::Delivered);

        $this->assertTrue($order->status->isTerminal());

        $this->expectException(DomainException::class);
        $this->machine->transition($order, OrderStatus::Cancelled);
    }

    #[Test]
    public function repeating_a_transition_is_idempotent(): void
    {
        $order = Order::factory()->create();

        $this->machine->transition($order, OrderStatus::Accepted);
        $this->machine->transition($order->fresh(), OrderStatus::Accepted);
        $this->machine->transition($order->fresh(), OrderStatus::Accepted);

        // A flaky connection in a kitchen, or a double tap, is not an error -
        // but it must not write three events either.
        $this->assertSame(1, OrderEvent::where('order_id', $order->id)->count());
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
    }

    #[Test]
    public function the_kitchen_may_move_its_own_stages(): void
    {
        $staff = User::factory()->staff()->create();
        $order = Order::factory()->create();

        $order = $this->machine->kitchenTransition($order, OrderStatus::Accepted, $staff);
        $order = $this->machine->kitchenTransition($order, OrderStatus::Preparing, $staff);
        $order = $this->machine->kitchenTransition($order, OrderStatus::Ready, $staff);

        $this->assertSame(OrderStatus::Ready, $order->status);
        $this->assertTrue($order->status->isDispatchable());

        $event = OrderEvent::where('order_id', $order->id)->latest('id')->first();
        $this->assertSame('user', $event->actor_type);
        $this->assertSame($staff->id, $event->actor_id);
    }

    #[Test]
    public function the_kitchen_cannot_mark_an_order_picked_up_or_delivered(): void
    {
        // Asserts the English wording; the API's default language is French.
        app()->setLocale('en');

        $staff = User::factory()->staff()->create();
        $order = Order::factory()->status(OrderStatus::Dispatched)->create();

        // Letting a branch close out an order would let them mark food
        // delivered that never left the counter.
        foreach ([OrderStatus::PickedUp, OrderStatus::Delivered] as $forbidden) {
            try {
                $this->machine->kitchenTransition($order->fresh(), $forbidden, $staff);
                $this->fail("The kitchen must not be able to set {$forbidden->value}.");
            } catch (DomainException $e) {
                $this->assertSame('INVALID_STAGE_TRANSITION', $e->errorCode->value);
                $this->assertStringContainsString('dispatch', $e->details['hint']);
            }
        }

        $this->assertSame(OrderStatus::Dispatched, $order->fresh()->status);
    }

    #[Test]
    public function cancelling_records_the_reason(): void
    {
        $order = Order::factory()->status(OrderStatus::Preparing)->create();

        $order = $this->machine->transition(
            $order, OrderStatus::Cancelled, null, 'Customer unreachable'
        );

        $this->assertSame('Customer unreachable', $order->cancellation_reason);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame(
            'Customer unreachable',
            OrderEvent::where('order_id', $order->id)->latest('id')->first()->reason
        );
    }

    #[Test]
    public function an_order_may_be_cancelled_from_any_stage_before_delivery(): void
    {
        foreach ([
            OrderStatus::Placed,
            OrderStatus::Accepted,
            OrderStatus::Preparing,
            OrderStatus::Ready,
            OrderStatus::Dispatched,
            OrderStatus::PickedUp,
        ] as $stage) {
            $order = Order::factory()->status($stage)->create();

            $this->assertSame(
                OrderStatus::Cancelled,
                $this->machine->transition($order, OrderStatus::Cancelled, null, 'Test')->status,
                "Should be able to cancel from {$stage->value}"
            );
        }
    }

    #[Test]
    public function the_event_history_cannot_be_rewritten(): void
    {
        $order = Order::factory()->create();
        $this->machine->transition($order, OrderStatus::Accepted);

        $event = OrderEvent::where('order_id', $order->id)->first();

        $this->expectException(\LogicException::class);
        $event->update(['to_status' => 'delivered']);
    }

    #[Test]
    public function only_ready_orders_are_dispatchable(): void
    {
        foreach (OrderStatus::cases() as $status) {
            $this->assertSame(
                $status === OrderStatus::Ready,
                $status->isDispatchable(),
                "{$status->value} dispatchability is wrong"
            );
        }
    }

    // --- Stock comes back on cancellation ---------------------------------------------

    /**
     * An order for 3 of a counted item at its own branch, with a second branch
     * of the same restaurant counting the same item separately.
     *
     * @return array{0: Order, 1: BranchMenuItem, 2: BranchMenuItem}
     */
    private function orderTakingStock(int $left, int $ordered): array
    {
        $order = Order::factory()->create();
        $item = MenuItem::factory()->create();
        $otherBranch = Branch::factory()->create(['restaurant_id' => $order->branch->restaurant_id]);

        $own = BranchMenuItem::create([
            'branch_id' => $order->branch_id,
            'menu_item_id' => $item->id,
            'availability' => Availability::Available,
            'stock_count' => $left,
        ]);
        $other = BranchMenuItem::create([
            'branch_id' => $otherBranch->id,
            'menu_item_id' => $item->id,
            'availability' => Availability::Available,
            'stock_count' => 40,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $item->id,
            'name' => $item->name,
            'unit_price_centimes' => $item->price_centimes,
            'quantity' => $ordered,
            'line_total_centimes' => $item->price_centimes * $ordered,
        ]);

        return [$order, $own, $other];
    }

    #[Test]
    public function cancelling_before_cooking_returns_stock_to_the_orders_own_branch_only(): void
    {
        [$order, $own, $other] = $this->orderTakingStock(left: 0, ordered: 3);

        $this->machine->transition($order, OrderStatus::Accepted);
        $this->machine->transition($order->fresh(), OrderStatus::Cancelled, reason: 'Customer changed their mind');

        $this->assertSame(3, $own->fresh()->stock_count);
        // Same restaurant, different branch: its shelf is its own.
        $this->assertSame(40, $other->fresh()->stock_count);
    }

    #[Test]
    public function cancelling_after_cooking_started_keeps_the_stock_used(): void
    {
        [$order, $own] = $this->orderTakingStock(left: 2, ordered: 3);

        $this->machine->transition($order, OrderStatus::Accepted);
        $this->machine->transition($order->fresh(), OrderStatus::Preparing);
        $this->machine->transition($order->fresh(), OrderStatus::Cancelled);

        $this->assertSame(2, $own->fresh()->stock_count);
    }

    #[Test]
    public function an_item_the_branch_does_not_count_stays_uncounted(): void
    {
        [$order, $own] = $this->orderTakingStock(left: 5, ordered: 2);
        $own->update(['stock_count' => null]);

        $this->machine->transition($order, OrderStatus::Cancelled);
        $this->machine->transition($order->fresh(), OrderStatus::Cancelled);

        $this->assertNull($own->fresh()->stock_count);
    }

    #[Test]
    public function a_repeated_cancel_does_not_return_stock_twice(): void
    {
        [$order, $own] = $this->orderTakingStock(left: 1, ordered: 2);

        $this->machine->transition($order, OrderStatus::Cancelled);
        $this->machine->transition($order->fresh(), OrderStatus::Cancelled);

        $this->assertSame(3, $own->fresh()->stock_count);
    }
}
