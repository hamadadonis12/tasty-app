<?php

declare(strict_types=1);

/*
 * Partner API and webhooks (tracker G-126). docs/api/partner.md is the
 * partners' own documentation.
 */
return [

    'webhooks' => [
        /*
         * Webhooks are sent from the domain-event outbox. With this on, the
         * outbox is written even without Kafka (events.outbox.enabled), and
         * `php artisan partners:webhooks` sends them. Off: endpoints can be
         * set up, and nothing is sent.
         */
        'enabled' => (bool) env('PARTNER_WEBHOOKS_ENABLED', false),

        // A partner that does not answer within this many seconds has failed this try.
        'timeout_seconds' => (int) env('PARTNER_WEBHOOK_TIMEOUT_SECONDS', 5),

        // Tries per event, waiting longer each time (30 s, 1 min, 2 min ... up to 6 h).
        'max_attempts' => (int) env('PARTNER_WEBHOOK_MAX_ATTEMPTS', 10),
        'retry_base_seconds' => (int) env('PARTNER_WEBHOOK_RETRY_BASE_SECONDS', 30),
        'retry_max_seconds' => (int) env('PARTNER_WEBHOOK_RETRY_MAX_SECONDS', 21600),

        // An endpoint that fails this many tries in a row is switched off
        // until an administrator switches it back on.
        'disable_after_failures' => (int) env('PARTNER_WEBHOOK_DISABLE_AFTER_FAILURES', 20),

        // Events older than this are not sent (NF-158): switching webhooks
        // on, or a worker that was down, does not send a backlog of old
        // events. They are marked read; partners catch up from the API.
        'max_event_age_minutes' => (int) env('PARTNER_WEBHOOK_MAX_EVENT_AGE_MINUTES', 60),

        // Events read from the outbox, and deliveries sent, per round.
        'batch_size' => (int) env('PARTNER_WEBHOOK_BATCH_SIZE', 100),

        // How many endpoints are sent to at once, each its oldest due
        // delivery; never two at once to one endpoint (NF-157).
        'concurrency' => (int) env('PARTNER_WEBHOOK_CONCURRENCY', 8),

        // At most this many deliveries to one endpoint per round, and none
        // more after a failure, so one slow partner cannot hold up the rest.
        'per_endpoint_per_round' => (int) env('PARTNER_WEBHOOK_PER_ENDPOINT_PER_ROUND', 10),

        // How long the delivery log is kept.
        'keep_days' => (int) env('PARTNER_WEBHOOK_KEEP_DAYS', 30),

        // Only for a developer machine: lets a webhook reach localhost. The
        // address checks stay on everywhere else, whatever this says.
        'allow_private_addresses' => (bool) env('PARTNER_WEBHOOK_ALLOW_PRIVATE', false),
    ],

    'api' => [
        // Requests per minute per key, counted once the key is verified.
        'per_minute' => (int) env('PARTNER_API_PER_MINUTE', 120),

        // Requests with a refused key per minute per address (NF-161). They
        // never count against a key's own limit.
        'failed_per_minute' => (int) env('PARTNER_API_FAILED_PER_MINUTE', 30),
    ],
];
