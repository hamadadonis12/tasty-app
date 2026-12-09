<?php

declare(strict_types=1);

namespace App\Application\Partners;

/**
 * What a partner app may read, and which events it may subscribe to
 * (tracker G-126). docs/api/partner.md lists the same.
 */
final class PartnerScopes
{
    public const ORDERS_READ = 'orders:read';

    public const MENU_READ = 'menu:read';

    public const ALL = [self::ORDERS_READ, self::MENU_READ];

    /** Domain events a webhook endpoint may receive (docs/events). */
    public const EVENT_TYPES = [
        'order.placed',
        'order.status_changed',
        'delivery.created',
        'delivery.assigned',
        'delivery.stage_changed',
        'payment.status_changed',
    ];
}
