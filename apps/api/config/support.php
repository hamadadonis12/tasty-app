<?php

declare(strict_types=1);

/*
 * Customer support (audit G-129, HungerStation plan S2).
 *
 * When support answers a case comes from the response targets by priority
 * (support_sla_targets, set in the admin console; built-in defaults when
 * that table is empty): that time is the "reply by" the customer is shown.
 */
return [
    /*
     * Photos a customer adds to a problem report: the missing drink, the
     * wrong dish. Kept like proof-of-delivery photos (re-encoded without
     * metadata, encrypted, shown only through short-lived links), and
     * deleted retention.dispute_photos_days after the report is closed.
     */
    'dispute_photos' => [
        // How many one report may carry.
        'max_per_report' => (int) env('SUPPORT_DISPUTE_PHOTOS_MAX', 3),
        // Largest upload accepted, in kilobytes.
        'max_kilobytes' => (int) env('SUPPORT_DISPUTE_PHOTO_MAX_KB', 8192),
        // How long a link to a photo works.
        'link_minutes' => (int) env('SUPPORT_DISPUTE_PHOTO_LINK_MINUTES', 5),
    ],
];
