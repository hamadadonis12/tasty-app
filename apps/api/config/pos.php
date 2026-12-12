<?php

declare(strict_types=1);

/*
 * POS integrations (docs/integrations/pos-api.md). Events reach the POS
 * through the partner webhook sender, so PARTNER_WEBHOOKS_ENABLED must be on
 * for anything to be sent (config/partners.php).
 */
return [
    // A new order the POS has not taken after this many seconds is shown and
    // rung in the kitchen portal, as if there were no POS (the fallback).
    'fallback_after_seconds' => (int) env('POS_FALLBACK_AFTER_SECONDS', 60),

    // An order the POS received but nobody accepted after this many seconds
    // is rung in the kitchen portal too.
    'accept_alert_after_seconds' => (int) env('POS_ACCEPT_ALERT_AFTER_SECONDS', 180),

    // A new order not delivered to the POS within this many minutes is not
    // sent any more: the kitchen has it in the portal by then.
    'max_order_age_minutes' => (int) env('POS_MAX_ORDER_AGE_MINUTES', 30),

    // How often the store status of connected branches is compared with the
    // last one sent (store.status_changed), in seconds.
    'store_check_seconds' => (int) env('POS_STORE_CHECK_SECONDS', 30),

    'api' => [
        // Requests per minute per key, once the key is verified.
        'per_minute' => (int) env('POS_API_PER_MINUTE', 300),
        // Menu pushes per hour per location.
        'menu_pushes_per_hour' => (int) env('POS_MENU_PUSHES_PER_HOUR', 30),
        // The largest menu accepted, in items.
        'max_menu_items' => (int) env('POS_MAX_MENU_ITEMS', 2000),
        // How long an Idempotency-Key is remembered, in hours.
        'idempotency_hours' => (int) env('POS_IDEMPOTENCY_HOURS', 24),
    ],

    'menu' => [
        // Images sent by URL are fetched (https, public addresses only) up to this size.
        'image_max_bytes' => (int) env('POS_MENU_IMAGE_MAX_BYTES', 5_000_000),
        'fetch_images' => (bool) env('POS_MENU_FETCH_IMAGES', true),
        // Menu imports kept for the log, in days.
        'keep_days' => (int) env('POS_MENU_IMPORT_KEEP_DAYS', 30),
    ],
];
