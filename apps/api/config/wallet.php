<?php

declare(strict_types=1);

/*
 * The customer wallet (docs/ops/wallet.md).
 *
 * These are the defaults. Finance changes them on the admin console's
 * Wallet settings page; what is saved there is laid over these values
 * (PlatformSettings, key "wallet"), and every change is on the audit trail.
 *
 * Every switch starts OFF. In the Democratic Republic of the Congo, keeping
 * customers' money and letting them send it to each other is electronic
 * money: it needs an e-money licence from the Banque Centrale du Congo, or a
 * licensed partner (a bank or e-money issuer) who holds the money. Do not
 * turn the wallet on in production until that is in place.
 *
 * Amounts are in the wallet currency's minor unit (centimes): 100000 is
 * 1 000 FC.
 */
return [
    // The wallet as a whole: the Wallet page, its balance, paying with it.
    'enabled' => (bool) env('WALLET_ENABLED', false),
    // Adding money by mobile money (or card, once a card provider exists).
    'topups_enabled' => false,
    // Sending money to another TastyLife account.
    'transfers_enabled' => false,
    // Using the balance at checkout (needs the wallet on).
    'pay_with_wallet_enabled' => true,

    // The wallet holds one currency.
    'currency' => 'CDF',

    // The most one customer may hold. A top-up or transfer that would go
    // over it is refused.
    'max_balance_centimes' => 200_000_000,

    'topup' => [
        'min_centimes' => 100_000,
        'max_centimes' => 50_000_000,
        // Added in the last 24 hours, all top-ups together.
        'daily_max_centimes' => 100_000_000,
    ],

    'transfer' => [
        'min_centimes' => 50_000,
        'max_centimes' => 20_000_000,
        // Sent in the last 24 hours / 30 days.
        'daily_max_centimes' => 50_000_000,
        'monthly_max_centimes' => 300_000_000,
        // How many transfers a customer may send in 24 hours.
        'daily_count' => 10,
        // How many different people a customer may send to in 24 hours.
        'daily_recipients' => 5,
        // Velocity: more than this many transfers in one hour is refused and
        // flagged on the risk page.
        'hourly_count' => 5,
        // A new account may not send money before it is this many days old.
        'min_account_age_days' => 1,
        // A single transfer of at least this much is flagged on the risk
        // page for a person to look at (it still goes through).
        'review_above_centimes' => 10_000_000,
        // The two-step confirmation: how long the code is good for and how
        // many wrong codes end the attempt.
        'confirm_minutes' => 10,
        'confirm_attempts' => 3,
    ],

    // Manual adjustments by finance: the largest single adjustment.
    'adjustment_max_centimes' => 50_000_000,

    /*
     * The card provider for saved cards and card top-ups. None is connected
     * yet: "none" hides cards in the app. "simulated" moves no money and only
     * works in local and testing.
     */
    'card_gateway' => env('WALLET_CARD_GATEWAY', 'none'),
    'card_simulated_secret' => env('WALLET_CARD_SIMULATED_SECRET') ?: hash('sha256', 'wallet.cards.simulated|'.env('APP_KEY')),
];
