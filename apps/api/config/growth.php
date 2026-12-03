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
];
