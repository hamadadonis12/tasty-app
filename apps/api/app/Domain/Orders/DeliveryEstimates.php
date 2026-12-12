<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Carbon\CarbonImmutable;

/**
 * When an order's live delivery expects to reach the customer (HungerStation
 * plan S4: cancelling a very late order for a refund).
 *
 * The estimate is on the delivery (Fulfilment's data), and Ordering may not
 * read deliveries, so Ordering asks through this and Fulfilment answers it
 * (Deliveries\OrderDeliveryEstimates); the service container joins the two.
 * It is the same estimate the customer's arrival window is drawn from.
 */
interface DeliveryEstimates
{
    /** Null when the order has no live delivery, or its delivery has no estimate yet. */
    public function dropoffEta(int $orderId): ?CarbonImmutable;
}
