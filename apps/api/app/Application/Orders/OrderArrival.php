<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Models\Delivery;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * When a delivery should reach the customer, as a short window
 * ("11:45 - 12:00"), and whether it is still on time.
 *
 * Read from the delivery's own arrival estimate (dropoff_eta_at), the same
 * time the lock-screen card shows. Before a delivery exists there is no
 * estimate, and none is invented: the app then shows no time at all.
 *
 * The window starts on a five-minute mark at or before the estimate minus
 * five minutes and lasts fifteen minutes, so it always contains the
 * estimate and every app shows the same two times. "late" means the end of
 * the window has passed and the order is still not delivered.
 */
final class OrderArrival
{
    public const WINDOW_MINUTES = 15;

    /**
     * @return array{from: string, to: string, eta_at: string, status: 'on_time'|'late'}|null
     */
    public static function for(Order $order, ?CarbonInterface $now = null): ?array
    {
        if ($order->status->isTerminal() || $order->isScheduled()) {
            return null;
        }

        if (($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup') {
            return null;
        }

        $delivery = $order->getRelationValue('delivery');
        $eta = $delivery instanceof Delivery ? $delivery->getAttribute('dropoff_eta_at') : null;

        if (! $eta instanceof CarbonInterface) {
            return null;
        }

        $eta = CarbonImmutable::instance($eta);
        $start = $eta->subMinutes(5)->second(0);
        $from = $start->minute($start->minute - ($start->minute % 5));
        $to = $from->addMinutes(self::WINDOW_MINUTES);
        $now = CarbonImmutable::instance($now ?? now());

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'eta_at' => $eta->toIso8601String(),
            'status' => $now->greaterThan($to) ? 'late' : 'on_time',
        ];
    }
}
