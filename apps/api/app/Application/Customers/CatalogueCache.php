<?php

declare(strict_types=1);

namespace App\Application\Customers;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * What a guest browses, kept for a short while.
 *
 * The restaurant list and every menu were rebuilt from the database on every
 * request: a menu is five eager-loaded tables, and the Home screen asks for it
 * on every scroll. Under a lunch rush that is the same answer computed
 * thousands of times.
 *
 * Invalidation is by version rather than by key. Any write to anything a guest
 * can see - a menu item, a price, an availability, opening hours, a closure, a
 * promotion, a restaurant's status - bumps one counter, and every cached
 * answer built under the old counter is simply never read again. That makes a
 * change visible on the next request, without this class having to know which
 * of a hundred cached menus a given modifier appears in.
 *
 * Nothing that decides whether an order is accepted is read from here. Order
 * placement re-checks prices, stock, hours and coverage against the database
 * inside its own transaction, so a stale entry can at worst show a customer
 * something that is then refused - never accept something it should not.
 */
final class CatalogueCache
{
    private const VERSION_KEY = 'catalogue:version';

    /** Menus change rarely and are expensive to build. */
    public const MENU_SECONDS = 300;

    /**
     * Shorter, because "open now" changes at opening time with no write to
     * bump the version.
     */
    public const LISTING_SECONDS = 60;

    /**
     * Kept per language: an answer holds cuisine and tag names and labels in
     * the language of the request that built it, and must not be served to a
     * reader who asked for another (lang/README.md).
     */
    public function remember(string $key, int $seconds, Closure $build): mixed
    {
        $locale = app()->getLocale();

        return Cache::remember("catalogue:{$this->version()}:{$locale}:{$key}", $seconds, $build);
    }

    public function bump(): void
    {
        // add() then increment(): increment on a missing key is not portable
        // across cache stores.
        Cache::add(self::VERSION_KEY, 1);
        Cache::increment(self::VERSION_KEY);
    }

    private function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }
}
