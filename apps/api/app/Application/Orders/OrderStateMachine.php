<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\OrderBecameReady;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only way an order's status changes.
 *
 * Nothing else writes orders.status. Every accepted move records an event in
 * the same transaction, so the history cannot disagree with the current state.
 */
final class OrderStateMachine
{
    public function __construct(private readonly EventBus $events) {}

    public function transition(
        Order $order,
        OrderStatus $to,
        ?User $actor = null,
        ?string $reason = null,
    ): Order {
        return DB::transaction(function () use ($order, $to, $actor, $reason): Order {
            // Locked for the duration: two staff tapping "Ready" at once must
            // not both pass the check and write two events.
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status;

            // Idempotent. A retried request - a flaky connection in a kitchen,
            // a double tap - is not an error and must not duplicate the event.
            if ($from === $to) {
                return $order;
            }

            if (! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => $to->value,
                    'allowed' => array_map(fn (OrderStatus $s): string => $s->value, $from->allowedNext()),
                ]);
            }

            $order->status = $to;
            $this->stampTimestamp($order, $to, $reason);
            $order->save();

            OrderEvent::create([
                'order_id' => $order->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'actor_type' => $actor === null ? 'system' : 'user',
                'actor_id' => $actor?->id,
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            $this->events->orderChanged($order, $from->value, $to->value);

            // After the commit, by the event's own contract: a transition that
            // rolls back must not start dispatch for an order still cooking.
            if ($to === OrderStatus::Ready) {
                OrderBecameReady::dispatch($order->id);
            }

            return $order->fresh();
        });
    }

    /**
     * Kitchen-initiated moves.
     *
     * Separate entry point so a restaurant user physically cannot reach the
     * stages the driver owns. Letting a branch mark an order delivered would
     * let them close out food that never left the counter.
     */
    public function kitchenTransition(Order $order, OrderStatus $to, User $actor): Order
    {
        if (! $to->isKitchenOwned()) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $order->status->value,
                'to' => $to->value,
                'allowed' => array_values(array_map(
                    fn (OrderStatus $s): string => $s->value,
                    array_filter($order->status->allowedNext(), fn (OrderStatus $s): bool => $s->isKitchenOwned()),
                )),
                'hint' => __('This stage is controlled by dispatch, not the kitchen.'),
            ]);
        }

        return $this->transition($order, $to, $actor);
    }

    private function stampTimestamp(Order $order, OrderStatus $to, ?string $reason): void
    {
        match ($to) {
            OrderStatus::Accepted => $order->accepted_at = now(),
            OrderStatus::Ready => $order->ready_at = now(),
            OrderStatus::Delivered => $order->delivered_at = now(),
            OrderStatus::Cancelled => tap($order, function (Order $o) use ($reason): void {
                $o->cancelled_at = now();
                $o->cancellation_reason = $reason;
            }),
            default => null,
        };
    }
}
