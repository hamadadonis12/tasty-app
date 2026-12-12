<?php

declare(strict_types=1);

namespace App\Domain\Orders;

use Carbon\CarbonImmutable;

/**
 * Until when an order's customer may call its driver in the app, shown on
 * the customer's order and tracking (`calls_allowed_until`,
 * docs/ops/in-app-calls.md).
 *
 * Ordering may not call Fulfilment, which owns deliveries and the call rule
 * (docs/architecture/service-boundaries.md), so Ordering asks here and
 * Fulfilment answers (DeliveryCalls), with the same rule its call endpoint
 * applies; the service container joins the two.
 */
interface DriverCallWindow
{
    /**
     * Null when there is nobody to call: no driver ever carried the order,
     * the driver was taken off it, or calls are switched off for this
     * customer. While a driver is working the delivery there is no end yet,
     * and the answer is the earliest the window could close (now plus the
     * window after delivery). After delivery or cancellation it is that
     * moment plus the window, in the past once the window has closed.
     */
    public function customerMayCallUntil(int $orderId): ?CarbonImmutable;
}
