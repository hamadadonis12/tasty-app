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
];
