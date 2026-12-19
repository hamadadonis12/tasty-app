<?php

declare(strict_types=1);

namespace App\Domain\Growth;

use DateTimeInterface;

/**
 * How many orders a customer had delivered in a period, for the monthly order
 * challenge (Growth). The orders are Ordering's data, so Growth asks through
 * this and Ordering answers it (Orders\CustomerDeliveredOrders).
 */
interface DeliveredOrders
{
    public function countFor(int $customerId, DateTimeInterface $from, DateTimeInterface $to): int;
}
