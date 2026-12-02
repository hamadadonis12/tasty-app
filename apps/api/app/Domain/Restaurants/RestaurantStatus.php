<?php

declare(strict_types=1);

namespace App\Domain\Restaurants;

enum RestaurantStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed';

    /**
     * Only an active restaurant may take orders or be promoted. Everything
     * else - pending review, suspended by an administrator, permanently closed
     * - is excluded from customer-facing results.
     */
    public function isOrderable(): bool
    {
        return $this === self::Active;
    }

    public function requiresReason(): bool
    {
        return in_array($this, [self::Suspended, self::Closed], true);
    }
}
