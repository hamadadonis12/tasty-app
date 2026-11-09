<?php

declare(strict_types=1);

namespace App\Domain\Menus;

/**
 * Whether a branch can sell an item right now.
 *
 * Three states, not a boolean, because they mean different things to the
 * person reading the menu and to the owner managing it.
 */
enum Availability: string
{
    /** On the menu and orderable. */
    case Available = 'available';

    /**
     * Sold out for the rest of today's service. Still visible, marked
     * unavailable, and it returns by itself when the branch next opens - so an
     * owner who runs out of buns at 20:00 does not have to remember to switch
     * it back on at 08:00.
     */
    case OutOfStockUntilOpen = 'out_of_stock_until_open';

    /**
     * Off the menu entirely. A seasonal dish, or one being reworked. Does not
     * come back on its own.
     */
    case Hidden = 'hidden';

    public function isOrderable(): bool
    {
        return $this === self::Available;
    }

    public function isVisibleToCustomers(): bool
    {
        return $this !== self::Hidden;
    }

    /**
     * Whether flipping into this state can be undone by flipping back.
     *
     * Availability changes save immediately and offer Undo; that is only safe
     * because nothing about them is destructive.
     */
    public function isReversible(): bool
    {
        return true;
    }

    public function label(): string
    {
        return match ($this) {
            self::Available => __('Available'),
            self::OutOfStockUntilOpen => __('Out of stock until next opening'),
            self::Hidden => __('Hidden'),
        };
    }
}
