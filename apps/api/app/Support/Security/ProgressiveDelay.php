<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;

/**
 * A limit that slows down instead of locking out (review L3).
 *
 * A free allowance inside a window; past it, each further attempt must come
 * a little later than the one before - doubling from `baseSeconds` up to
 * `maxSeconds`. Guessing stays slow, while a person is never kept waiting
 * longer than `maxSeconds` by it.
 *
 * The attempt is claimed atomically before the work it guards (PR #53 review,
 * finding 1). Checking first and recording after a password hash let every
 * request arriving in that window through at once; now the counter is
 * incremented and the slot taken with an atomic add, so of many parallel
 * attempts exactly one gets each slot.
 *
 * Callers usually let addresses the person has used before skip it entirely
 * (KnownSignIns, LoginLimits).
 */
final class ProgressiveDelay
{
    public function __construct(
        private readonly string $key,
        private readonly int $free,
        private readonly int $windowSeconds,
        private readonly int $baseSeconds,
        private readonly int $maxSeconds,
    ) {}

    /**
     * Claim the right to make one attempt now.
     *
     * @return int 0 when the attempt may go ahead (and is counted), otherwise
     *             about how many seconds to wait
     */
    public function attempt(): int
    {
        $countKey = 'progressive-delay:'.hash('sha256', $this->key).':count';
        $slotKey = 'progressive-delay:'.hash('sha256', $this->key).':slot';

        // add() starts the window only once; increment() is atomic and keeps
        // the expiry.
        $started = Cache::add($countKey, 0, now()->addSeconds($this->windowSeconds));
        $count = (int) Cache::increment($countKey);

        /*
         * The window ended between the two calls (PR #60 review): add() saw
         * the old count, which then expired, and increment() started a new
         * one - with no expiry, as Redis INCR does, so the delay would never
         * reset for this key. A count of 1 that add() did not create is that
         * case; it gets the window it should have had. (Laravel's own
         * RateLimiter::hit() guards the same gap.)
         */
        if (! $started && $count === 1) {
            Cache::touch($countKey, now()->addSeconds($this->windowSeconds));
        }

        if ($count <= $this->free) {
            return 0;
        }

        $delay = min($this->maxSeconds, $this->baseSeconds * (2 ** min(20, $count - $this->free - 1)));

        // Only one caller can create the slot; it stays taken for $delay.
        return Cache::add($slotKey, 1, now()->addSeconds($delay)) ? 0 : $delay;
    }
}
