<?php

declare(strict_types=1);

/*
 * Messages from TastyLife to many customers or drivers at once (tracker
 * G-127, #51). Sent in batches, one after another, so a message to every
 * customer cannot flood the push service or the database, and limited so
 * nobody's phone is turned into an advertising board.
 */
return [
    // People per batch, and the pause between two batches.
    'batch_size' => (int) env('BROADCAST_BATCH_SIZE', 500),
    'pause_seconds' => (int) env('BROADCAST_PAUSE_SECONDS', 2),

    // Messages that may be started to customers (and, apart, to drivers) in
    // any 24 hours, by all administrators together.
    'daily_limit' => (int) env('BROADCAST_DAILY_LIMIT', 3),

    // A message still going out that no batch has moved on for this long has
    // stalled: its batches probably stopped, and it may be resumed from the
    // console. Longer than a batch and its retries take (about 4 minutes).
    'stalled_after_minutes' => (int) env('BROADCAST_STALLED_AFTER_MINUTES', 10),

    // A message still undelivered after this is stale; the push service drops it.
    'push_ttl_hours' => (int) env('BROADCAST_PUSH_TTL_HOURS', 24),

    // "Customers in a city": people who ordered from a restaurant there in
    // this many days. Customers have no home city of their own.
    'city_customer_days' => (int) env('BROADCAST_CITY_CUSTOMER_DAYS', 180),
];
