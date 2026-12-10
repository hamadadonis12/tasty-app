<?php

declare(strict_types=1);

namespace App\Events;

/**
 * A driver was offered a delivery (tracker G-181).
 *
 * The realtime feed tells the open app; Notifications decides whether to
 * wake a locked phone (Notifications/PushNotifier). The feed used to
 * call the Notifications module itself.
 */
final class OfferMade implements ModuleEvent
{
    public function __construct(
        public readonly int $driverId,
        public readonly int $deliveryId,
    ) {}
}
