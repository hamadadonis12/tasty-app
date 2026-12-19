<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Realtime\EventBus;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Events\OrderEstimateChanged;
use App\Models\Order;
use Throwable;

/**
 * The kitchen's own word on how long an order takes (close-out): "accept,
 * ready in 25 minutes" from a POS, the restaurant portal or automatic
 * acceptance.
 *
 * Saved on the order as the minutes, the time it should be ready, and - for
 * a delivery - when it should reach the customer: ready time plus the trip
 * and the time to find a driver (OrderScheduling::travelMinutes, the same
 * estimate orders for later are planned with). Until a driver is found
 * there is no delivery estimate, so the customer's arrival window and the
 * iPhone's Live Activity use this one; the delivery's own estimate takes
 * over once there is a delivery.
 *
 * A new figure replaces the old one ("10 more minutes" from the POS counts
 * from now). The customer's screens are told at once and the Live Activity
 * is updated.
 */
final class KitchenEstimate
{
    /** The longest a kitchen may say; anything longer is surely a typo. */
    public const MAX_MINUTES = 240;

    public function __construct(
        private readonly OrderScheduling $scheduling,
        private readonly H3Index $h3,
        private readonly EventBus $events,
    ) {}

    /**
     * Record the kitchen's minutes for an order it is working on. Does
     * nothing for an order that is not accepted or being prepared: once it
     * is ready, the delivery's estimate is the one that counts.
     */
    public function record(Order $order, int $minutes, int $delayMinutes = 0): void
    {
        if (! in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing], true)) {
            return;
        }

        $minutes = max(1, min(self::MAX_MINUTES, $minutes));
        $ready = now()->addMinutes($minutes);
        $pickup = ($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup';

        $arrival = $pickup
            ? null
            : $ready->copy()->addMinutes($this->scheduling->travelMinutes($order->branch, $this->dropoffCell($order), false));
        $order->forceFill([
            'preparation_minutes' => $minutes,
            'estimated_ready_at' => $ready,
            'estimated_arrival_at' => $arrival,
            // The first arrival time given is the promise (on-time promise):
            // later estimates move the window, never the promise.
            'promised_arrival_at' => $order->getAttribute('promised_arrival_at') ?? $arrival,
        ])->save();

        // Every screen showing the order reads it again; the lock-screen card
        // gets the new window (Notifications).
        $this->events->orderUpdated($order, 'estimate');
        event(new OrderEstimateChanged((int) $order->id, $delayMinutes));
    }

    /**
     * The kitchen is running late: the ready time moves by these minutes
     * (from the current estimate, or from now if there is none or it has
     * passed), and so does the customer's arrival window. The customer is
     * told (PushNotifier::onOrderEstimateChanged). Returns false for an
     * order the kitchen is no longer working on.
     */
    public function delay(Order $order, int $extraMinutes): bool
    {
        if (! in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing], true)) {
            return false;
        }

        $current = $order->getAttribute('estimated_ready_at');
        $base = $current !== null && $current->isFuture() ? $current->copy() : now();
        $minutes = (int) ceil(now()->diffInSeconds($base->addMinutes($extraMinutes)) / 60);

        $this->record($order, $minutes, $extraMinutes);

        return true;
    }

    private function dropoffCell(Order $order): ?string
    {
        $dropoff = $order->dropoff();
        if ($dropoff['lat'] === null || $dropoff['lng'] === null) {
            return null;
        }

        try {
            return $this->h3->latLngToCell($dropoff['lat'], $dropoff['lng'], (int) config('dispatch.h3.resolution'));
        } catch (Throwable) {
            return null;
        }
    }
}
