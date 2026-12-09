<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;

/**
 * A limit that slows down instead of locking out (review L3).
 *
 * A hard per-account limit ("50 wrong passwords an hour, then nothing") lets
 * any stranger lock a chosen person out by spending that allowance for them.
 * This one gives a free allowance inside a window; past it, each further
 * attempt must wait a little longer after the previous one - doubling from
 * `baseSeconds` up to `maxSeconds` - and never longer than that. Guessing
 * stays slow (one try per `maxSeconds` at most), while the real person is
 * never kept out for more than `maxSeconds` at a time.
 *
 * Callers usually let addresses the person has used successfully before skip
 * it entirely (KnownAddresses), so someone who keeps taking every slot still
 * does not reach the real person on their usual network.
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

    /** Seconds to wait before the next attempt may run; 0 when it may run now. */
    public function retryAfter(): int
    {
        $count = (int) Cache::get($this->countKey(), 0);

        if ($count < $this->free) {
            return 0;
        }

        $delay = min($this->maxSeconds, $this->baseSeconds * (2 ** min(20, $count - $this->free)));
        $last = (int) Cache::get($this->lastKey(), 0);

        return max(0, $last + $delay - now()->getTimestamp());
    }

    /** Count an attempt (a wrong password, a code sent). */
    public function record(): void
    {
        $ttl = now()->addSeconds($this->windowSeconds);

        // add() starts the window only once; increment() keeps its expiry.
        Cache::add($this->countKey(), 0, $ttl);
        Cache::increment($this->countKey());
        Cache::put($this->lastKey(), now()->getTimestamp(), $ttl);
    }

    private function countKey(): string
    {
        return 'progressive-delay:'.hash('sha256', $this->key).':count';
    }

    private function lastKey(): string
    {
        return 'progressive-delay:'.hash('sha256', $this->key).':last';
    }
}
