<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Domain\Growth\DeliveredOrders;
use App\Domain\Orders\OrderStatus;
use App\Models\Order;
use DateTimeInterface;

/** Answers Growth's DeliveredOrders port from the orders. */
final class CustomerDeliveredOrders implements DeliveredOrders
{
    public function countFor(int $customerId, DateTimeInterface $from, DateTimeInterface $to): int
    {
        return Order::query()
            ->where('customer_id', $customerId)
            ->where('status', OrderStatus::Delivered->value)
            ->where('delivered_at', '>=', $from)
            ->where('delivered_at', '<', $to)
            ->count();
    }
}
