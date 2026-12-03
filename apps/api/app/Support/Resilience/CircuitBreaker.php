<?php

declare(strict_types=1);

namespace App\Support\Resilience;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stops calling a service that keeps failing (audit G-96).
 *
 * Closed: calls go through. After $failureThreshold failures in a row the
 * breaker opens: for $openSeconds every call is refused at once with
 * CircuitOpenException, so a dead SMS provider or Kafka costs a quick
 * refusal instead of a timeout per request or job. When that time is up,
 * exactly one caller is let through as a probe (half open): success closes
 * the breaker, failure opens it again.
 *
 * State lives in the cache (Redis in production), shared by every web and
 * queue worker. If the cache itself fails, the breaker gets out of the way
 * and the call goes through: it must never be the reason something breaks.
 */
final class CircuitBreaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half_open';

    public function __construct(
        private readonly string $name,
        private readonly Repository $cache,
        private readonly int $failureThreshold = 5,
        private readonly int $openSeconds = 30,
        /** @var (Closure(): int)|null */
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * Runs $call through the breaker.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  (Closure(Throwable): bool)|null  $counts  whether a failure is the
     *                                                   service's fault (default: every exception)
     * @return T
     *
     * @throws CircuitOpenException while the breaker is open
     */
    public function call(Closure $call, ?Closure $counts = null): mixed
    {
        $probe = $this->admit();

        try {
            $result = $call();
        } catch (Throwable $e) {
            if ($counts === null || $counts($e)) {
                $this->failed($probe);
            } elseif ($probe) {
                $this->succeeded();
            }

            throw $e;
        }

        $this->succeeded();

        return $result;
    }

    public function state(): string
    {
        $openUntil = $this->read('open_until');

        if ($openUntil === null) {
            return self::CLOSED;
        }

        return $openUntil > $this->now() ? self::OPEN : self::HALF_OPEN;
    }

    public function name(): string
    {
        return $this->name;
    }

    /** Forgets everything: the next call goes through as if new. */
    public function reset(): void
    {
        $this->guard(fn () => $this->cache->deleteMultiple([$this->key('failures'), $this->key('open_until'), $this->key('probe')]));
    }

    /**
     * Whether this call may go ahead, and whether it is the half-open probe.
     *
     * @throws CircuitOpenException
     */
    private function admit(): bool
    {
        $openUntil = $this->read('open_until');

        if ($openUntil === null) {
            return false;
        }

        if ($openUntil > $this->now()) {
            throw new CircuitOpenException($this->name, $openUntil - $this->now());
        }

        // Half open: one caller probes, the rest are still refused. The
        // probe's claim expires on its own, so a probe that died mid-call
        // does not keep the breaker shut for ever.
        $claimed = $this->guard(fn () => $this->cache->add($this->key('probe'), 1, max(5, $this->openSeconds)), true);

        if (! $claimed) {
            throw new CircuitOpenException($this->name, 1);
        }

        return true;
    }

    private function failed(bool $probe): void
    {
        $failures = $probe ? $this->failureThreshold : (int) $this->guard(function (): int {
            $this->cache->add($this->key('failures'), 0, $this->openSeconds * 10);

            return (int) $this->cache->increment($this->key('failures'));
        }, 0);

        if ($failures < $this->failureThreshold) {
            return;
        }

        $this->guard(function (): void {
            $this->cache->put($this->key('open_until'), $this->now() + $this->openSeconds, $this->openSeconds * 10);
            $this->cache->forget($this->key('probe'));
            $this->cache->forget($this->key('failures'));
        });

        Log::warning('Circuit breaker opened: calls to this service are paused.', [
            'service' => $this->name,
            'seconds' => $this->openSeconds,
            'after_failures' => $failures,
        ]);
    }

    private function succeeded(): void
    {
        $wasOpen = $this->read('open_until') !== null;

        if ($wasOpen || $this->read('failures') !== null) {
            $this->reset();
        }

        if ($wasOpen) {
            Log::info('Circuit breaker closed: the service answers again.', ['service' => $this->name]);
        }
    }

    private function read(string $part): ?int
    {
        $value = $this->guard(fn () => $this->cache->get($this->key($part)));

        return is_numeric($value) ? (int) $value : null;
    }

    private function key(string $part): string
    {
        return "circuit:{$this->name}:{$part}";
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  T  $fallback
     * @return T
     */
    private function guard(Closure $work, mixed $fallback = null): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            Log::warning('Circuit breaker state unavailable; calling the service anyway.', [
                'service' => $this->name,
                'error' => $e->getMessage(),
            ]);

            return $fallback;
        }
    }
}
