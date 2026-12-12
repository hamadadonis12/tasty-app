<?php

declare(strict_types=1);

/*
 * Marketing campaigns (close-out: marketing and push).
 *
 * Sending works like broadcasts: one batch of customers after another, with
 * a pause between batches, so a campaign to every customer reaches them over
 * minutes instead of hitting the database and the push service at once. The
 * push service has its own limit per second on top (PUSH_MAX_PER_SECOND).
 */
return [
    // Customers per batch, and the pause between two batches of one run.
    'batch_size' => (int) env('MARKETING_BATCH_SIZE', 500),
    'pause_seconds' => (int) env('MARKETING_PAUSE_SECONDS', 2),

    // A run with no progress for this long may be resumed.
    'stalled_after_minutes' => (int) env('MARKETING_STALLED_AFTER_MINUTES', 10),

    // A marketing push not shown by then is dropped by the push service.
    'push_ttl_hours' => (int) env('MARKETING_PUSH_TTL_HOURS', 12),

    // Held back by quiet hours for longer than this, a message is dropped.
    'defer_max_hours' => (int) env('MARKETING_DEFER_MAX_HOURS', 18),

    // People an automated campaign may write to per round (every five minutes).
    'trigger_round_limit' => (int) env('MARKETING_TRIGGER_ROUND_LIMIT', 1000),

    // Test sends: at most this many staff accounts per send.
    'test_recipients_max' => 10,

    /*
     * Through the outbox and Kafka to the push service when Kafka is set up
     * (KAFKA_BROKERS); straight from the API (PushGateway) otherwise.
     */
    'use_outbox' => (bool) env('MARKETING_USE_OUTBOX', (string) env('KAFKA_BROKERS', '') !== ''),

    // SMS is off unless switched on here and an SMS provider is set up.
    'sms_enabled' => (bool) env('MARKETING_SMS_ENABLED', false),

    /*
     * Also require "marketing_push" in the consent record (App\Application\
     * Privacy\Consents, from the consent work) when that code is present.
     * Off only for a deliberate, documented reason.
     */
    'use_consent_records' => (bool) env('MARKETING_USE_CONSENT_RECORDS', true),
    'consent_records_class' => 'App\\Application\\Privacy\\Consents',

    // What {first_name} becomes when a customer's name is unknown.
    'first_name_fallback' => ['en' => 'there', 'fr' => 'à vous'],
];
