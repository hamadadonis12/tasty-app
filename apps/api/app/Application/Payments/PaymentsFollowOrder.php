<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Events\OrderCancelled;
use App\Models\Order;

/**
 * Payments' side of an order being cancelled (tracker G-181, audit NF-022).
 *
 * Ordering used to call PaymentService itself; it now announces the
 * cancellation and Payments settles the money: a waiting payment is
 * stopped, a completed one flagged for refund. Runs in the cancellation's
 * transaction, which already holds the order row, so the lock order stays
 * (deliveries ->) order -> payment.
 */
final class PaymentsFollowOrder
{
    public function __construct(private readonly PaymentService $payments) {}

    public function orderCancelled(OrderCancelled $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null) {
            $this->payments->orderCancelled($order);
        }
    }
}
