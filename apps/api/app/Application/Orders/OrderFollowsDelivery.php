<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\Referrals;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Events\DeliveryAssigned;
use App\Events\DeliveryCancelledByOperations;
use App\Events\DeliveryDelivered;
use App\Events\DeliveryFoundNoDriver;
use App\Events\DeliveryPickedUp;
use App\Events\FailedDeliveryResolved;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The order kept in step with its delivery (tracker G-181).
 *
 * The two are separate records - the kitchen owns one, the road owns the
 * other - but they describe the same job, and letting them drift means the
 * restaurant's screen still says Ready while the food is in the customer's
 * hands. Fulfilment used to move the order by calling OrderStateMachine
 * itself; it now announces what happened to the delivery and Ordering moves
 * its own order here.
 *
 * Every handler runs inside Fulfilment's transaction, which already holds
 * the delivery row, so the lock order stays delivery, then order
 * (docs/architecture/locking.md). An exception here rolls the delivery's
 * change back too, as the direct call did.
 *
 * Only forward moves are attempted, and an illegal one is skipped rather
 * than thrown: the delivery has already happened, and refusing to record it
 * because the order was in an unexpected state would lose the fact that
 * matters most.
 */
final class OrderFollowsDelivery
{
    public function __construct(
        private readonly OrderStateMachine $orders,
        private readonly LoyaltyLedger $loyalty,
        private readonly Referrals $referrals,
    ) {}

    /**
     * Assignment moves the order to dispatched. Without this the
     * restaurant's board would still read Ready while a driver was already
     * on their way to collect it.
     */
    public function assigned(DeliveryAssigned $event): void
    {
        $this->moveForward($event->orderId, OrderStatus::Dispatched);
    }

    public function pickedUp(DeliveryPickedUp $event): void
    {
        $this->moveForward($event->orderId, OrderStatus::PickedUp);
    }

    /**
     * Delivered, and points are awarded here and nowhere else for a
     * delivery.
     *
     * Earning on delivery rather than on placement means an order that is
     * cancelled after payment never earned anything - the alternative is
     * clawing points back from someone who did nothing wrong. This runs
     * inside the same transaction as the stage change, and the ledger's
     * unique index on order_id makes a retried completion award once.
     */
    public function delivered(DeliveryDelivered $event): void
    {
        if (! $this->moveForward($event->orderId, OrderStatus::Delivered)) {
            return;
        }

        $delivered = Order::query()->find($event->orderId);

        if ($delivered instanceof Order) {
            $this->loyalty->earnForDelivered($delivered);
            // A referred customer's first delivery rewards their referrer
            // (audit G-127), in the same transaction.
            $this->referrals->orderDelivered($delivered->fresh() ?? $delivered);
        }
    }

    /**
     * A cancelled delivery used to leave the order stuck at dispatched or
     * picked up for ever (audit G-133): it is cancelled with the same person
     * and reason.
     */
    public function deliveryCancelled(DeliveryCancelledByOperations $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null && $order->status->canTransitionTo(OrderStatus::Cancelled)) {
            $this->orders->transition($order, OrderStatus::Cancelled, User::query()->find($event->actorUserId), $event->reason);
        }
    }

    /**
     * An order nobody would take is not left waiting for ever (audit G-134).
     * Dispatch has already checked, under the delivery lock, that it is
     * still waiting for a driver; only an order still at the restaurant is
     * cancelled. A DomainException (the order moved on in the meantime)
     * reaches dispatch, which ignores it.
     */
    public function foundNoDriver(DeliveryFoundNoDriver $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order === null || ! $order->status->canTransitionTo(OrderStatus::Cancelled)) {
            return;
        }

        Log::warning('No driver accepted a ready order; cancelling it.', [
            'order_id' => $order->id,
            'delivery_id' => $event->deliveryId,
        ]);

        $this->orders->transition(
            $order,
            OrderStatus::Cancelled,
            // A code, worded when shown (audit NF-054).
            reason: 'no_driver_accepted',
            code: CancellationReason::NoDriver,
            // Checked again on the locked order (review F3): a driver who
            // accepted after dispatch's select moved it to dispatched.
            guard: fn (Order $current): bool => $current->status === OrderStatus::Ready,
        );
    }

    /**
     * Operations closed a failed delivery (audit G-131): the order is
     * cancelled with what happened to the food as its reason; money already
     * paid is flagged for a refund by the cancellation.
     */
    public function failureResolved(FailedDeliveryResolved $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null && ! $order->status->isTerminal()) {
            $this->orders->transition(
                $order,
                OrderStatus::Cancelled,
                User::query()->find($event->actorUserId),
                $event->reason,
                CancellationReason::DeliveryFailed,
            );
        }
    }

    /** True if the order moved. */
    private function moveForward(int $orderId, OrderStatus $target): bool
    {
        $order = Order::query()->find($orderId);

        if ($order === null || ! $order->status->canTransitionTo($target)) {
            return false;
        }

        $this->orders->transition($order, $target);

        return true;
    }
}
