<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Events\DomainEvents;
use App\Application\Growth\DiscountCodes;
use App\Application\Menus\BranchStock;
use App\Application\Payments\PaymentService;
use App\Application\Realtime\EventBus;
use App\Application\Risk\RiskRules;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\OrderBecameReady;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The only way an order's status changes.
 *
 * Nothing else writes orders.status. Every accepted move records an event in
 * the same transaction, so the history cannot disagree with the current state.
 */
final class OrderStateMachine
{
    public function __construct(
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
    ) {}

    /**
     * Move an order to $to.
     *
     * $guard is the caller's own rule ("only while placed", "not once the
     * driver has it", "still unpaid"), checked on the locked row (audit
     * review F3). Callers used to check it on a copy read before the lock,
     * so a restaurant accepting, a driver picking up or a payment landing in
     * between was missed: a customer cancelled an accepted order, a job
     * cancelled a paid one. The guard receives the locked order and returns
     * false (or throws its own DomainException) to refuse; nothing is
     * written then.
     *
     * @param  (Closure(Order): bool)|null  $guard
     */
    public function transition(
        Order $order,
        OrderStatus $to,
        ?User $actor = null,
        ?string $reason = null,
        ?CancellationReason $code = null,
        ?Closure $guard = null,
    ): Order {
        return DB::transaction(function () use ($order, $to, $actor, $reason, $code, $guard): Order {
            /*
             * One lock order everywhere (audit G-97, docs/architecture/
             * locking.md): delivery rows first, then the order, then offers
             * and drivers. A cancellation touches the order's delivery, so it
             * takes the delivery lock before the order's - the order an
             * offer acceptance takes them in. Taken the other way round, a
             * driver accepting while the restaurant cancelled deadlocked and
             * one of the two failed with a server error.
             */
            if ($to === OrderStatus::Cancelled) {
                Delivery::where('order_id', $order->id)
                    ->whereNotIn('stage', [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');
            }

            // Locked for the duration: two staff tapping "Ready" at once must
            // not both pass the check and write two events.
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status;

            // Idempotent. A retried request - a flaky connection in a kitchen,
            // a double tap - is not an error and must not duplicate the event.
            if ($from === $to) {
                return $order;
            }

            // The caller's rule, on the row as it is now (review F3).
            if ($guard !== null && $guard($order) === false) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => $to->value,
                    'allowed' => [],
                    'hint' => 'state_changed',
                ], __('This order changed in the meantime. Refresh and try again.'));
            }

            // An order waiting for its mobile-money payment can only be
            // cancelled: nobody starts cooking food that is not paid for
            // (tracker RM-21).
            if ($order->isAwaitingPayment() && $to !== OrderStatus::Cancelled) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => $to->value,
                    'allowed' => [OrderStatus::Cancelled->value],
                    'hint' => 'awaiting_payment',
                ], __('This order is waiting for its payment.'));
            }

            // A pickup order goes from ready to collected, never to a driver
            // (audit G-131).
            $allowed = $from->allowedNextFor($order->isPickup());

            if (! in_array($to, $allowed, true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $from->value,
                    'to' => $to->value,
                    'allowed' => array_map(fn (OrderStatus $s): string => $s->value, $allowed),
                ]);
            }

            $order->status = $to;
            $this->stampTimestamp($order, $to, $reason, $code);

            /*
             * A cash pickup was paid at the counter: the restaurant holds the
             * money (review F1). Recorded so its statement charges the
             * commission instead of paying out money it already has, and so
             * reconciliation sees the order as paid.
             */
            if ($to === OrderStatus::Delivered && $order->isPickup() && $order->getAttribute('cash_collected_at') === null) {
                $cash = $order->cashToCollect();
                if ($cash > 0) {
                    $order->forceFill([
                        'cash_collected_centimes' => $cash,
                        'cash_collected_at' => now(),
                        'cash_collected_by' => 'restaurant',
                    ]);
                }
            }

            $order->save();

            OrderEvent::create([
                'order_id' => $order->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'actor_type' => $actor === null ? 'system' : 'user',
                'actor_id' => $actor?->id,
                'actor_user_id' => $actor?->id,
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            if ($to === OrderStatus::Cancelled) {
                /** @var OrderStatus $previous cast by the model, see Order::casts() */
                $previous = $from;
                $this->returnStock($order, $previous);
                $this->closeLiveDeliveries($order, $actor, $reason);

                // Points spent on an order that did not happen go back to the
                // customer (audit G-135).
                app(LoyaltyLedger::class)->reverse($order);
                // A discount code's use is given back (audit G-127).
                app(DiscountCodes::class)->release($order);

                // And money: a waiting payment is stopped, a completed one
                // flagged for refund (audit NF-022).
                app(PaymentService::class)->orderCancelled($order);
            }

            $this->events->orderChanged($order, $from->value, $to->value);
            $this->domainEvents->orderStatusChanged($order, $from->value, $to->value, $actor);

            // After the commit, by the event's own contract: a transition that
            // rolls back must not start dispatch for an order still cooking.
            // A pickup order needs no driver (audit G-131).
            if ($to === OrderStatus::Ready && ! $order->isPickup()) {
                OrderBecameReady::dispatch($order->id);
            }

            // Collected at the counter: points are earned as for a delivery.
            if ($to === OrderStatus::Delivered && $order->isPickup()) {
                app(LoyaltyLedger::class)->earnForDelivered($order);
            }

            // A customer who keeps cancelling is noticed (audit G-118).
            if ($to === OrderStatus::Cancelled && $code === CancellationReason::CustomerCancelled) {
                app(RiskRules::class)->customerCancelled($order);
            }

            return $order->fresh();
        });
    }

    /**
     * A cancelled order takes its delivery with it.
     *
     * Before this, cancelling an order left its delivery open: drivers kept
     * being offered it and could be paid for food nobody wanted (audit G-133,
     * N-04). Open offers are closed and the driver is freed at once.
     */
    private function closeLiveDeliveries(Order $order, ?User $actor, ?string $reason): void
    {
        $live = Delivery::where('order_id', $order->id)
            ->whereNotIn('stage', [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])
            ->lockForUpdate()
            ->get();

        foreach ($live as $delivery) {
            /** @var DeliveryStage $from */
            $from = $delivery->stage;

            $delivery->forceFill([
                'stage' => DeliveryStage::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason ?? 'order_cancelled',
            ])->save();

            DeliveryEvent::create([
                'delivery_id' => $delivery->id,
                'from_stage' => $from->value,
                'to_stage' => DeliveryStage::Cancelled->value,
                'actor_type' => $actor === null ? 'system' : 'user',
                'actor_id' => $actor?->id,
                'actor_user_id' => $actor?->id,
                // A code; the order's own history carries its reason (NF-054).
                'reason' => 'order_cancelled',
                'occurred_at' => now(),
            ]);

            $offered = DispatchOffer::where('delivery_id', $delivery->id)->where('status', 'offered');
            $askedDrivers = (clone $offered)->pluck('driver_id');
            $offered->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

            // Drivers who were being asked are free for other orders at once,
            // and told, so the offer leaves their screen (audit NF-043).
            Driver::whereIn('id', $askedDrivers)->update(['idle_since' => now()]);

            foreach (Driver::whereIn('id', $askedDrivers)->get() as $asked) {
                $this->events->offerTaken($asked, $delivery);
            }

            $delivery->driver?->forceFill(['idle_since' => now()])->save();

            $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value);
            $this->domainEvents->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value, $actor === null ? 'system' : 'admin');
        }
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
        // The customer collected a pickup order at the counter (G-131): the
        // one time a restaurant closes an order out itself, because there is
        // no driver to do it.
        if ($to === OrderStatus::Delivered && $order->isPickup()) {
            return $this->transition($order, $to, $actor, 'Collected by the customer');
        }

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

    /**
     * Put a cancelled order's portions back on its branch's shelf.
     *
     * Placement took them out of this branch's stock_count, and nothing else
     * puts them back. Only before cooking starts: once the kitchen is
     * preparing, the food is used whether or not it is delivered, so giving
     * it back would leave the count higher than what is really on the shelf.
     *
     * Only the order's own branch is touched, and only rows that count stock
     * (a null stock_count means the branch does not count that item). Runs
     * inside the transition's transaction, so a cancellation that rolls back
     * returns nothing.
     */
    private function returnStock(Order $order, OrderStatus $from): void
    {
        // An order for later took its stock when it was placed (G-124).
        if (! in_array($from, [OrderStatus::Scheduled, OrderStatus::Placed, OrderStatus::Accepted], true)) {
            return;
        }

        $quantities = DB::table('order_items')
            ->where('order_id', $order->id)
            ->whereNotNull('menu_item_id')
            ->groupBy('menu_item_id')
            ->selectRaw('menu_item_id, sum(quantity) as quantity')
            ->pluck('quantity', 'menu_item_id');

        // A combo's counted dishes go back too (audit G-125).
        foreach (DB::table('order_items')->where('order_id', $order->id)->whereNotNull('menu_combo_id')->get(['quantity', 'components']) as $row) {
            foreach ((array) json_decode((string) $row->components, true) as $part) {
                $id = (int) ($part['menu_item_id'] ?? 0);
                if ($id > 0) {
                    $quantities[$id] = (int) ($quantities[$id] ?? 0) + (int) $row->quantity * (int) ($part['quantity'] ?? 1);
                }
            }
        }

        // The menu module puts it back (audit NF-055).
        app(BranchStock::class)->giveBack((int) $order->branch_id, array_map('intval', $quantities->all()));
    }

    private function stampTimestamp(Order $order, OrderStatus $to, ?string $reason, ?CancellationReason $code): void
    {
        match ($to) {
            // Only an order for later reaches placed by a transition: the
            // moment the scheduler handed it to the kitchen (G-124).
            OrderStatus::Placed => $order->setAttribute('released_at', now()),
            OrderStatus::Accepted => $order->accepted_at = now(),
            OrderStatus::Ready => $order->ready_at = now(),
            OrderStatus::Delivered => $order->delivered_at = now(),
            OrderStatus::Cancelled => tap($order, function (Order $o) use ($reason, $code): void {
                $o->cancelled_at = now();
                // The note is internal; the code is what the customer reads.
                $o->cancellation_reason = $reason;
                $o->cancellation_code = ($code ?? CancellationReason::Operations)->value;
            }),
            default => null,
        };
    }
}
