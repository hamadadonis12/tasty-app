<?php

declare(strict_types=1);

/*
 * Protection around the services the API calls (audit G-96).
 *
 * Each outside service has a circuit breaker: after `failures` failures in a
 * row it is not called at all for `open_seconds`, so a slow or broken
 * provider costs one quick refusal instead of a timeout on every request or
 * job. Then one call is let through to see whether it is back.
 *
 * The state is kept in the cache (Redis in production), so every web worker
 * and queue worker sees the same breaker.
 */

$breaker = fn (string $name, int $failures, int $open): array => [
    'failures' => (int) env("CIRCUIT_{$name}_FAILURES", $failures),
    'open_seconds' => (int) env("CIRCUIT_{$name}_OPEN_SECONDS", $open),
];

return [
    'enabled' => (bool) env('CIRCUIT_BREAKERS_ENABLED', true),

    'breakers' => [
        // Africa's Talking. The send job retries; an open breaker just makes
        // its retry quick.
        'sms' => $breaker('SMS', 5, 60),
        // Firebase, when the API sends push itself (no Kafka).
        'fcm' => $breaker('FCM', 5, 60),
        // Reverb broadcasts, after a commit, inside the request. Clients fall
        // back to polling, so this opens early.
        'realtime' => $breaker('REALTIME', 3, 30),
        // Kafka, for push notifications and the outbox relay.
        'kafka' => $breaker('KAFKA', 3, 30),
    ],

    // Timeouts on outside HTTP calls, in seconds.
    'http' => [
        'connect_timeout' => (float) env('OUTBOUND_CONNECT_TIMEOUT_SECONDS', 3),
        'timeout' => (float) env('OUTBOUND_TIMEOUT_SECONDS', 8),
        // Retries inside one call, only when the connection could not be
        // made (nothing was sent, so nothing can be sent twice).
        'connect_retries' => (int) env('OUTBOUND_CONNECT_RETRIES', 2),
        'retry_base_ms' => (int) env('OUTBOUND_RETRY_BASE_MS', 200),
    ],
];
