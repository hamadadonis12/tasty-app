<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A delivery's driver or stage went out on the realtime feed (trackers G-181,
 * CA-10).
 *
 * Notifications brings the customer's iPhone lock-screen card up to date
 * (Notifications/PushNotifier). The feed announces it rather than calling
 * the Notifications module itself.
 */
final class DeliveryShown implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
    ) {}
}
