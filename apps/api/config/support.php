<?php

declare(strict_types=1);

/*
 * Problems reported on an order from the app (package "After ordering",
 * item 2; docs/ops/order-help.md).
 *
 * The automatic resolution rules: a small, clear problem (an item missing,
 * the wrong item) from a customer with a clean record is settled at once,
 * as points or a refund, instead of waiting for support. Everything else,
 * and anything a check stops, becomes a case for a person. These are the
 * starting values; administrators change them in the console (stored in
 * platform_settings under "auto_resolution"). Amounts are in centimes of
 * Congolese francs (100 centimes = 1 FC); orders in another currency always
 * go to a person.
 */
return [
    'auto_resolution' => [
        // The master switch.
        'enabled' => (bool) env('SUPPORT_AUTO_RESOLUTION', true),

        // Per kind of problem: settled automatically up to max_centimes,
        // as 'points' (added to the customer's points) or 'refund' (a refund
        // of a mobile-money payment; a cash order gets points instead).
        // charge_restaurant: the amount is taken from the restaurant's next
        // statement, as for a dispute resolved by support. photo_required:
        // only with a photo of the problem.
        'reasons' => [
            'missing_items' => ['enabled' => true, 'max_centimes' => 1_500_000, 'outcome' => 'points', 'charge_restaurant' => true, 'photo_required' => false],
            'wrong_items' => ['enabled' => true, 'max_centimes' => 1_500_000, 'outcome' => 'points', 'charge_restaurant' => true, 'photo_required' => true],
            'quality' => ['enabled' => false, 'max_centimes' => 1_000_000, 'outcome' => 'points', 'charge_restaurant' => true, 'photo_required' => true],
            'late_delivery' => ['enabled' => false, 'max_centimes' => 300_000, 'outcome' => 'points', 'charge_restaurant' => false, 'photo_required' => false],
            'overcharged' => ['enabled' => false, 'max_centimes' => 500_000, 'outcome' => 'refund', 'charge_restaurant' => false, 'photo_required' => false],
            // "Never arrived" always goes to a person: there is nothing
            // small or clear about it.
        ],

        // Limits per customer: settled automatically at most this many
        // times and this much in 24 hours.
        'daily_count_per_customer' => 1,
        'daily_centimes_per_customer' => 2_000_000,

        // Fraud checks. A customer with more problems than this in 30 days
        // is not settled automatically and is flagged for the risk team.
        'max_claims_30_days' => 3,
        // At least this many delivered orders before anything is automatic.
        'min_delivered_orders' => 2,
        // Only for a problem reported within this many hours of delivery.
        'within_hours' => 48,
    ],

    // Photos sent with a problem: how many, and the largest accepted (KB).
    'photos' => [
        'max_count' => 3,
        'max_kilobytes' => 8192,
        // How long a link to a photo works, in minutes.
        'link_minutes' => 5,
    ],

    // Live support chat (close-out).
    'chat' => [
        // A new chat should get its first answer within this many minutes.
        'first_response_minutes' => (int) env('SUPPORT_CHAT_FIRST_RESPONSE_MINUTES', 3),
        // After that, each customer message should be answered within this.
        'reply_minutes' => (int) env('SUPPORT_CHAT_REPLY_MINUTES', 5),
        // The largest payment a support agent may give back on their own, in
        // minor units per currency. Above it, the finance permission is needed.
        'refund_limit_minor' => [
            'CDF' => (int) env('SUPPORT_REFUND_LIMIT_CDF', 5_000_000),
            'USD' => (int) env('SUPPORT_REFUND_LIMIT_USD', 2_000),
        ],
    ],
];
