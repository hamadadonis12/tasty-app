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

    /*
     * Trust and safety v2 (enterprise gaps B4).
     *
     * Velocity: how many times one phone (its install id), one network
     * address or one phone number may do something in a window of minutes.
     * Going over the limit takes the rule's action:
     *
     *  - allow:   let it through, and write the decision down (watch only);
     *  - step_up: ask the customer for a code sent to their phone first;
     *  - hold:    take the order, but keep it from drivers until someone looks;
     *  - block:   refuse it.
     *
     * step_up and hold only apply to orders: before an account exists there
     * is no phone to send a code to and nothing to hold, so sign-ups and code
     * requests may only allow or block. Every decision other than a plain
     * pass is written to risk_decisions, and a hold or a block also raises a
     * flag for the risk team.
     */
    'velocity' => [
        'orders' => [
            'device' => ['enabled' => true, 'max' => 6, 'window_minutes' => 60, 'action' => 'step_up'],
            'ip' => ['enabled' => false, 'max' => 30, 'window_minutes' => 60, 'action' => 'allow'],
            'phone' => ['enabled' => true, 'max' => 6, 'window_minutes' => 60, 'action' => 'step_up'],
        ],
        'cancellations' => [
            'device' => ['enabled' => true, 'max' => 4, 'window_minutes' => 1440, 'action' => 'hold'],
            'ip' => ['enabled' => false, 'max' => 20, 'window_minutes' => 1440, 'action' => 'allow'],
            'phone' => ['enabled' => true, 'max' => 4, 'window_minutes' => 1440, 'action' => 'hold'],
        ],
        'failed_payments' => [
            'device' => ['enabled' => true, 'max' => 5, 'window_minutes' => 60, 'action' => 'step_up'],
            'ip' => ['enabled' => false, 'max' => 30, 'window_minutes' => 60, 'action' => 'allow'],
            'phone' => ['enabled' => true, 'max' => 5, 'window_minutes' => 60, 'action' => 'step_up'],
        ],
        'signups' => [
            'device' => ['enabled' => true, 'max' => 3, 'window_minutes' => 10080, 'action' => 'block'],
            // Many people share one address under carrier NAT in Kinshasa,
            // so the address rules start switched off or as watch-only.
            'ip' => ['enabled' => true, 'max' => 50, 'window_minutes' => 60, 'action' => 'allow'],
            'phone' => ['enabled' => true, 'max' => 2, 'window_minutes' => 43200, 'action' => 'block'],
        ],
        'otp_requests' => [
            'device' => ['enabled' => true, 'max' => 10, 'window_minutes' => 60, 'action' => 'block'],
            'ip' => ['enabled' => false, 'max' => 100, 'window_minutes' => 60, 'action' => 'allow'],
            'phone' => ['enabled' => true, 'max' => 10, 'window_minutes' => 60, 'action' => 'block'],
        ],
    ],

    /*
     * Promotions: how many different accounts may get the same promotion
     * from one phone (install id), one phone number, or one mobile-money
     * number. One account's own limit ("once per customer") stays on the
     * code; these stop the same person opening new accounts to get it again.
     * A use on an order that is then cancelled is given back. 0 = no limit.
     *
     * - discount_code: the same code;
     * - first_order: any first-order-only code (a second "first order");
     * - referral: being referred at all (one referred account per phone).
     */
    'promo_limits' => [
        'discount_code' => ['enabled' => true, 'accounts_per_device' => 1, 'accounts_per_phone' => 1, 'accounts_per_payment' => 1],
        'first_order' => ['enabled' => true, 'accounts_per_device' => 1, 'accounts_per_phone' => 1, 'accounts_per_payment' => 1],
        'referral' => ['enabled' => true, 'accounts_per_device' => 1, 'accounts_per_phone' => 1, 'accounts_per_payment' => 1],
    ],

    /*
     * App integrity: Play Integrity on Android, App Attest (or DeviceCheck)
     * on iPhones; config/integrity.php holds the keys. Only used for a
     * platform whose keys are set. "failed" is a phone or app that did not
     * pass; "missing" is no check at all from that phone in the last
     * max_age_minutes (an old app, or the check could not run).
     */
    'app_integrity' => [
        'enabled' => true,
        'failed_action' => 'hold',
        'missing_action' => 'allow',
        'max_age_minutes' => 30,
    ],

    // Driver positions made up by a mock-location app (Android) or marked
    // simulated by iOS: never used for dispatch, and this many in the window
    // raise a flag on the driver.
    'mock_location' => [
        'enabled' => true,
        'count' => 3,
        'window_minutes' => 60,
    ],

    // How long the counting log (risk_events) and integrity checks are kept:
    // longer than the longest window a rule may have (90 days).
    'keep_events_days' => 95,
];
