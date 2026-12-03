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

    /**
     * Where a restaurant can go from here (audit G-176).
     *
     * Any status used to jump to any other - an active restaurant back to
     * "pending", a closed one straight to "active" without anyone noticing it
     * had been closed. Pending is only the start; closed can be reopened,
     * deliberately, by making it active again.
     *
     * @return array<int, self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Active, self::Closed],
            self::Active => [self::Suspended, self::Closed],
            self::Suspended => [self::Active, self::Closed],
            self::Closed => [self::Active],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function requiresReason(): bool
    {
        return in_array($this, [self::Suspended, self::Closed], true);
    }
}
