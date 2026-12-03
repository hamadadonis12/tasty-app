<?php

declare(strict_types=1);

/**
 * Fraud and risk rules (audit G-118): the starting thresholds.
 *
 * Administrators change them in the console (stored in platform_settings
 * under "risk"); these are the values used until someone does. Each rule
 * raises a flag for an administrator to review. Nothing here blocks an order
 * on its own unless hold_before_dispatch is switched on, and then only until
 * an administrator looks.
 */
return [
    // An order whose customer or device has an open flag waits for an
    // administrator before a driver is sent.
    'hold_before_dispatch' => (bool) env('RISK_HOLD_BEFORE_DISPATCH', false),

    // Many wrong handover codes from one driver: someone guessing codes.
    'failed_handover' => [
        'enabled' => true,
        'count' => 5,
        'window_hours' => 24,
    ],

    // A customer who keeps cancelling after ordering.
    'cancellations' => [
        'enabled' => true,
        'count' => 3,
        'window_days' => 7,
    ],

    // A brand-new account placing a large order to be paid in cash: the
    // food is cooked and carried, and nobody may be there to pay.
    'new_account_cash' => [
        'enabled' => true,
        'account_age_days' => 7,
        'order_total_centimes' => 5_000_000,
    ],

    // Many customer accounts signed in on one phone: one person farming
    // first-order offers or getting round a block.
    'shared_device' => [
        'enabled' => true,
        'accounts' => 3,
    ],
];
