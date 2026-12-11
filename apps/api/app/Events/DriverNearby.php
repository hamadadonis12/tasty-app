<?php

declare(strict_types=1);

namespace App\Events;

/**
 * The driver carrying an order came within about 500 m of its drop-off while
 * on the way (Fulfilment → Notifications; HungerStation plan D1).
 *
 * Sent once per delivery. Notifications tells the customer "Your driver is
 * close", unless they turned order updates off (Notifications/PushNotifier).
 */
final class DriverNearby implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $deliveryId,
    ) {}
}
