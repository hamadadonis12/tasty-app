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
    /*
     * Ordered for later (tracker G-124): priced and paid, but not yet the
     * restaurant's. The scheduler releases it as a placed order at the slot
     * minus preparation and travel time; until then the customer may cancel
     * it freely.
     */
    case Scheduled = 'scheduled';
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
            self::Scheduled => [self::Placed, self::Cancelled],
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

    /**
     * The next statuses for an order collected by the customer (audit G-131).
     *
     * A pickup order never has a driver: once ready, it is either collected
     * (delivered) at the counter or cancelled. Everything before ready is
     * the same as for a delivery.
     *
     * @return array<int, self>
     */
    public function allowedNextFor(bool $pickup): array
    {
        if ($pickup && $this === self::Ready) {
            return [self::Delivered, self::Cancelled];
        }

        if ($pickup && in_array($this, [self::Dispatched, self::PickedUp], true)) {
            return [self::Cancelled];
        }

        return $this->allowedNext();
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
            self::Scheduled => __('Scheduled'),
            self::Placed => __('New'),
            self::Accepted => __('Accepted'),
            self::Preparing => __('Preparing'),
            self::Ready => __('Ready'),
            self::Dispatched => __('Driver assigned'),
            self::PickedUp => __('On the way'),
            self::Delivered => __('Delivered'),
            self::Cancelled => __('Cancelled'),
        };
    }
}
