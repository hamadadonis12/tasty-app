<?php

declare(strict_types=1);

/*
 * In-app calls between an order's customer and its driver
 * (docs/ops/in-app-calls.md).
 *
 * The sound goes straight from phone to phone over the internet (WebRTC),
 * or through our own relay server (coturn, the "calls" profile in
 * deploy/compose.yml) when the two phones cannot reach each other directly,
 * which is common on mobile networks. Free: no telephone company involved.
 */
$list = static fn (?string $value): array => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [
    // How long a call rings before it counts as missed.
    'ring_seconds' => (int) env('CALLS_RING_SECONDS', 45),

    // Calls are allowed while the delivery is under way, and for this many
    // minutes after it was delivered or cancelled (a forgotten item, a
    // question about change), never later.
    'window_minutes_after' => (int) env('CALLS_WINDOW_MINUTES_AFTER', 30),

    // A call still open after this long is closed by the server (a phone
    // that crashed mid-call never says it hung up).
    'max_minutes' => (int) env('CALLS_MAX_MINUTES', 60),

    // Technical messages (offer, answer, network candidates) one call may
    // carry, and the size of one. Far above what a real call needs.
    'signals_per_call' => (int) env('CALLS_SIGNALS_PER_CALL', 300),
    'signal_max_chars' => 12000,

    // Extra STUN addresses (stun:host:port), comma-separated. Our own relay
    // answers STUN too, so this is usually empty.
    'stun_urls' => $list(env('CALLS_STUN_URLS')),

    /*
     * The relay (coturn) and its shared secret. Each call gets a username
     * and password made from the secret that stop working after ttl_seconds
     * (coturn's "REST API" scheme): nothing is stored, and a leaked password
     * is worthless an hour and a half later. The relay checks them again
     * when a call refreshes its relay, so they must outlast the longest
     * call (max_minutes) plus the ringing.
     *
     * Empty host or secret: no relay. Calls then only connect when the two
     * phones can reach each other directly (often not on mobile data), and
     * the apps say so.
     */
    'turn' => [
        'host' => trim((string) env('TURN_HOST', '')),
        'port' => (int) env('TURN_PORT', 3478),
        // TURN over TLS on this port (turns:), for networks that only let
        // HTTPS-like traffic out. 0: not offered.
        'tls_port' => (int) env('TURN_TLS_PORT', 0),
        'secret' => (string) env('TURN_SECRET', ''),
        'ttl_seconds' => (int) env('TURN_CREDENTIAL_TTL_SECONDS', 5400),
    ],
];
