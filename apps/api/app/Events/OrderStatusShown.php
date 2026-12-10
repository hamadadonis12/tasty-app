<?php

declare(strict_types=1);

namespace App\Events;

/**
 * An order's new status went out on the realtime feed (tracker G-181).
 *
 * Notifications decides whether it is worth a push to a locked phone
 * (Notifications/PushNotifier). The feed used to call the
 * Notifications module itself.
 */
final class OrderStatusShown implements ModuleEvent
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $to,
    ) {}
}
