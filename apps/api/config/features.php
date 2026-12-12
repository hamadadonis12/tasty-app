<?php

declare(strict_types=1);

/*
 * Feature flags.
 *
 * Each flag has a rollout percentage: 100 is everyone, 0 is nobody, and
 * anything between is a stable slice of signed-in users - the same people
 * stay in it as the percentage grows. An administrator can force a flag on
 * or off for everyone at once from the admin API, which overrides this file
 * until the override is cleared; that is the switch for a feature that has
 * just broken.
 *
 * Guests are counted only at 100%: with no account there is nothing stable
 * to slice by.
 */
return [

    'flags' => [
        'mobile-money-payments' => [
            'description' => 'Customers can pay for an order by mobile money.',
            'rollout_percent' => (int) env('FEATURE_MOBILE_MONEY_PERCENT', 100),
        ],
        'driver-self-signup' => [
            'description' => 'Drivers can apply from the app without an invitation.',
            'rollout_percent' => (int) env('FEATURE_DRIVER_SELF_SIGNUP_PERCENT', 100),
        ],
        'push-notifications' => [
            'description' => 'Order and offer updates are pushed to phones.',
            'rollout_percent' => (int) env('FEATURE_PUSH_NOTIFICATIONS_PERCENT', 100),
        ],
        // Customer and driver call each other inside the apps
        // (docs/ops/in-app-calls.md). Switching it off stops new calls only.
        'in-app-calls' => [
            'description' => 'Customers and drivers can call each other inside the apps, over the internet.',
            'rollout_percent' => (int) env('FEATURE_IN_APP_CALLS_PERCENT', 100),
        ],
        // Customer and driver write to each other during the delivery
        // (docs/ops/order-chat.md). Switching it off hides the chat.
        'order-chat' => [
            'description' => 'Customers and drivers can send each other messages during a delivery.',
            'rollout_percent' => (int) env('FEATURE_ORDER_CHAT_PERCENT', 100),
        ],
        // Off until switched on for a city from the console (tracker G-124).
        'grouped-deliveries' => [
            'description' => 'Dispatch may offer a driver a second order from the same branch, going the same way.',
            'rollout_percent' => (int) env('FEATURE_GROUPED_DELIVERIES_PERCENT', 0),
        ],
    ],

];
