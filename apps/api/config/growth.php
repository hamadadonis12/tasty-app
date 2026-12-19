<?php

declare(strict_types=1);

/*
 * Referrals and their abuse limits (audit G-127).
 *
 * A referrer is rewarded only after the referee's first order is delivered,
 * and only up to a number of rewards a month - the two limits that make a
 * farm of fake accounts pointless.
 */
return [
    'referrals' => [
        // Points the referrer receives.
        'reward_points' => (int) env('REFERRAL_REWARD_POINTS', 200),
        // The referee's first delivered order must be at least this, in
        // centimes of francs (other currencies are converted at the rate).
        'min_order_centimes' => (int) env('REFERRAL_MIN_ORDER_CENTIMES', 1000000),
        // A code can be entered this many days after signing up, at most.
        'apply_within_days' => (int) env('REFERRAL_APPLY_WITHIN_DAYS', 30),
        // Rewards one referrer may earn in thirty days.
        'max_rewards_per_month' => (int) env('REFERRAL_MAX_REWARDS_PER_MONTH', 10),
    ],

    /*
     * Goodwill points support may give a customer (tracker G-129). A point
     * is worth one franc when spent, so the defaults are about 50 000 CDF in
     * one gift and 100 000 CDF a month for one customer.
     *
     * And at most so many by one administrator in any 24 hours, to all
     * customers together (PR #60 review, NF-167): one account - mistaken,
     * careless or taken over - cannot hand out points without limit across
     * many customers. The default is six of the largest gifts a day.
     */
    'goodwill' => [
        'max_points_per_grant' => (int) env('GOODWILL_MAX_POINTS_PER_GRANT', 50000),
        'max_points_per_30_days' => (int) env('GOODWILL_MAX_POINTS_PER_30_DAYS', 100000),
        'max_points_per_admin_per_day' => (int) env('GOODWILL_MAX_POINTS_PER_ADMIN_PER_DAY', 300000),
    ],

    /*
     * The points programme (TastyLife Plus package). Defaults only: an
     * administrator changes them on the console's "Points rules" page, which
     * stores them in platform_settings under "loyalty" and audits each save
     * (App\Application\Growth\LoyaltyProgramme). The defaults are what the
     * app did before the page existed: 10 points per 1,000 FC of food, a
     * point worth 1 FC, no expiry.
     */
    'loyalty' => [
        'enabled' => true,
        'points_per_1000_fc' => 10,
        // What one point takes off when spent, in centimes of francs.
        'point_value_centimes' => 100,
        // Earning for a Plus member, in percent (200 = twice the points).
        // A Plus plan may set its own.
        'plus_multiplier_percent' => 200,
        // Months after it was earned that a point expires; 0 = never.
        'expiry_months' => 0,
        // How far ahead "expiring soon" looks, in days.
        'expiry_warning_days' => 30,
        'caps' => [
            // Most points one order may use; 0 = no limit.
            'max_points_per_order' => 0,
            // Most of the food (after offers and codes) points may pay, in percent.
            'max_share_of_food_percent' => 100,
            // Most points one delivered order may earn; 0 = no limit.
            'max_earned_per_order' => 0,
        ],
        'redeem' => [
            // Amounts the app offers as quick choices at checkout and on the
            // Points page ("1 000 pts = 1 000 FC off").
            'quick_points' => [500, 1000, 2500],
            // A free-delivery voucher bought with points.
            'free_delivery_voucher' => [
                'enabled' => false,
                'points' => 1500,
                'valid_days' => 30,
            ],
        ],
        // The monthly order challenge: bonus points when a customer's
        // delivered orders this month reach a milestone. Kept as
        // "orders:points" pairs, e.g. "5:200,10:500". Off by default.
        'challenge' => [
            'enabled' => false,
            'milestones' => '',
        ],
        // The on-time promise: when a delivered order arrives more than
        // late_minutes after the arrival time first promised, the customer
        // gets these points automatically. Off by default.
        'on_time' => [
            'enabled' => false,
            'late_minutes' => 15,
            'points' => 200,
        ],
    ],
];
