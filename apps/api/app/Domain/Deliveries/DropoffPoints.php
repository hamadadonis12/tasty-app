<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

/**
 * Where an order is to be dropped off, as a map point (HungerStation plan
 * D1: telling the customer their driver is close).
 *
 * The point is on the order's copy of the delivery address (Ordering's
 * data), and Fulfilment may not read orders, so Fulfilment asks through
 * this and Ordering answers it (Orders\OrderDropoffs); the service container
 * joins the two. Only the map point: never the street, building or
 * directions.
 */
interface DropoffPoints
{
    /** @return array{lat: float, lng: float}|null null for a pickup, or an order with no point */
    public function for(int $orderId): ?array;
}
