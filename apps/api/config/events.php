<?php

declare(strict_types=1);

/*
 * Domain events (audits G-87, G-181, G-88).
 *
 * Every change other parts of TastyLife may need to react to - an order
 * placed or cancelled, a delivery picked up, a driver approved, a payment
 * settled - is written to the outbox_messages table in the same transaction
 * as the change, and `php artisan outbox:relay` publishes it to Kafka, one
 * topic per domain. The message formats are in docs/events.
 *
 * Without KAFKA_BROKERS (or PARTNER_WEBHOOKS_ENABLED, tracker G-126) nothing
 * is written (there is nowhere to send it);
 * the realtime feed and push notifications work exactly as before either way.
 */

$brokers = array_values(array_filter(array_map('trim', explode(',', (string) env('KAFKA_BROKERS', '')))));

return [
    'outbox' => [
        // Kafka, or partner webhooks (config/partners.php), read the outbox.
        'enabled' => (bool) env('OUTBOX_ENABLED', $brokers !== [] || (bool) env('PARTNER_WEBHOOKS_ENABLED', false)),

        // tastylife.orders, tastylife.deliveries, ... Another prefix keeps a
        // staging cluster's topics apart from production's.
        'topic_prefix' => env('EVENTS_TOPIC_PREFIX', 'tastylife.'),

        // Rows read and published per round trip.
        'batch_size' => (int) env('OUTBOX_BATCH_SIZE', 200),

        // A message still failing after this many tries is set aside as dead
        // (docs/ops/runbooks.md) instead of being retried for ever.
        'max_attempts' => (int) env('OUTBOX_MAX_ATTEMPTS', 12),

        // Waits between tries, doubling from the first up to the last.
        'retry_base_seconds' => (int) env('OUTBOX_RETRY_BASE_SECONDS', 2),
        'retry_max_seconds' => (int) env('OUTBOX_RETRY_MAX_SECONDS', 300),

        // Published rows are kept this long for investigation, then deleted.
        'keep_published_hours' => (int) env('OUTBOX_KEEP_PUBLISHED_HOURS', 72),

        // How long the relay waits when there is nothing to send.
        'idle_sleep_ms' => (int) env('OUTBOX_IDLE_SLEEP_MS', 250),
    ],
];
