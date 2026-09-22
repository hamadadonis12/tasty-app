<?php

declare(strict_types=1);

namespace App\Domain\Orders;

/**
 * The order lifecycle.
 *
 * Ownership is split deliberately. The kitchen owns accepted, preparing and
 * ready; dispatch and the driver own everything after that. An owner cannot
 * mark an order picked up or delivered, because they are not the one holding
 * it - letting them would let a branch close out an order that never left.
 */
enum OrderStatus: string
{
    case Placed = 'placed';
    case Accepted = 'accepted';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Dispatched = 'dispatched';
    case PickedUp = 'picked_up';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /** @return array<int, self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Placed => [self::Accepted, self::Cancelled],
            self::Accepted => [self::Preparing, self::Cancelled],
            self::Preparing => [self::Ready, self::Cancelled],
            self::Ready => [self::Dispatched, self::Cancelled],
            self::Dispatched => [self::PickedUp, self::Cancelled],
            self::PickedUp => [self::Delivered, self::Cancelled],
            self::Delivered, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function isTerminal(): bool
    {
        return $this->allowedNext() === [];
    }

    /** Stages the kitchen may move an order into. */
    public function isKitchenOwned(): bool
    {
        return in_array($this, [self::Accepted, self::Preparing, self::Ready], true);
    }

    /** Ready, or already handed to dispatch. */
    public function isDispatchable(): bool
    {
        return $this === self::Ready;
    }

    public function label(): string
    {
        return match ($this) {
            self::Placed => 'New',
            self::Accepted => 'Accepted',
            self::Preparing => 'Preparing',
            self::Ready => 'Ready',
            self::Dispatched => 'Driver assigned',
            self::PickedUp => 'On the way',
            self::Delivered => 'Delivered',
            self::Cancelled => 'Cancelled',
        };
    }
}
