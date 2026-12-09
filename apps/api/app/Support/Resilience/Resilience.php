<?php

declare(strict_types=1);

namespace App\Support\Resilience;

use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Timeouts, retries and circuit breakers for calls to outside services
 * (audit G-96), configured in config/resilience.php.
 */
final class Resilience
{
    public function __construct(private readonly CacheManager $cache) {}

    public function breaker(string $name): CircuitBreaker
    {
        return new CircuitBreaker(
            $name,
            $this->cache->store(),
            (int) config("resilience.breakers.{$name}.failures", 5),
            (int) config("resilience.breakers.{$name}.open_seconds", 30),
        );
    }

    /**
     * Counts what is the service's fault: it could not be reached, or it
     * answered with a server error.
     */
    public static function outage(Throwable $e): bool
    {
        return $e instanceof ConnectionException || $e instanceof ServiceUnavailable;
    }

    /**
     * Runs $call behind the named breaker, or straight through when breakers
     * are switched off.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  (Closure(Throwable): bool)|null  $counts
     * @return T
     */
    public function guard(string $name, Closure $call, ?Closure $counts = null): mixed
    {
        if (! (bool) config('resilience.enabled', true)) {
            return $call();
        }

        return $this->breaker($name)->call($call, $counts);
    }

    /**
     * An HTTP client with the outbound timeouts, which retries - with a
     * growing, jittered wait - only when the connection could not be made.
     * A request that reached the provider is never repeated here: an SMS or a
     * push could otherwise go out twice. The caller's queued job retries
     * everything else.
     */
    public function http(): PendingRequest
    {
        $base = max(1, (int) config('resilience.http.retry_base_ms', 200));

        return Http::connectTimeout((float) config('resilience.http.connect_timeout', 3))
            ->timeout((float) config('resilience.http.timeout', 8))
            ->retry(
                max(1, 1 + (int) config('resilience.http.connect_retries', 2)),
                fn (int $attempt): int => self::backoffMs($attempt, $base),
                fn (Throwable $e): bool => $e instanceof ConnectionException && self::neverConnected($e),
                throw: false,
            );
    }

    /**
     * Exponential backoff with full jitter: a random wait up to base * 2^n,
     * so many workers retrying together do not all hit the service at once.
     */
    public static function backoffMs(int $attempt, int $baseMs, int $capMs = 5_000): int
    {
        return random_int((int) ($baseMs / 2), max((int) ($baseMs / 2), min($capMs, $baseMs * (2 ** max(0, $attempt - 1)))));
    }

    /** Whether a connection error happened before anything was sent. */
    public static function neverConnected(ConnectionException $e): bool
    {
        $message = strtolower($e->getMessage());

        // cURL 6 (DNS) and 7 (refused), and a connect - not read - timeout.
        return str_contains($message, 'could not resolve')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'failed to connect')
            || str_contains($message, 'connection timed out after');
    }
}
