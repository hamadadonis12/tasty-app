<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

enum PromotionState: string
{
    /** Created, but its start date has not arrived. */
    case Scheduled = 'scheduled';

    case Active = 'active';

    /** Temporarily off, without losing its schedule. */
    case Paused = 'paused';

    /** Ended early by an administrator. Does not restart. */
    case Stopped = 'stopped';

    /** Its end date passed. */
    case Expired = 'expired';

    /**
     * Whether this state could ever put a restaurant in front of a customer.
     *
     * Being in this state is necessary but not sufficient: the window, the
     * restaurant's status and the branch's availability are all checked
     * separately, because a promotion must never be able to override them.
     */
    public function couldBeVisible(): bool
    {
        return $this === self::Active;
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Stopped, self::Expired], true);
    }

    /** @return array<int, self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Scheduled => [self::Active, self::Paused, self::Stopped],
            self::Active => [self::Paused, self::Stopped, self::Expired],
            self::Paused => [self::Active, self::Stopped, self::Expired],
            self::Stopped, self::Expired => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => __('Scheduled'),
            self::Active => __('Active'),
            self::Paused => __('Paused'),
            self::Stopped => __('Stopped'),
            self::Expired => __('Expired'),
        };
    }
}
