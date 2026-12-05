<?php

declare(strict_types=1);

return [

    /*
     * Which mobile-money gateway takes payments.
     *
     * "simulated" moves no money and is only reachable in local and testing,
     * by the same rule as the SMS sender: anywhere else, with no real gateway
     * configured, starting a payment is refused rather than pretended. A real
     * adapter (an aggregator, or M-Pesa / Orange / Airtel directly) is added
     * as another value here once there is a merchant contract to configure.
     */
    'gateway' => env('PAYMENT_GATEWAY', 'simulated'),

    /*
     * The simulated gateway signs its callbacks like a real provider would,
     * so the webhook path is exercised for real. Derived from APP_KEY when not
     * set, which is enough for a local demo and nothing else.
     */
    'simulated' => [
        'webhook_secret' => env('PAYMENT_SIMULATED_WEBHOOK_SECRET') ?: hash('sha256', 'payments.simulated|'.env('APP_KEY')),
    ],

    // A signed callback older than this is refused, so a captured one cannot
    // be replayed later.
    'webhook_tolerance_seconds' => (int) env('PAYMENT_WEBHOOK_TOLERANCE_SECONDS', 300),

    /*
     * A payment the provider never answers for is given up after this long
     * so the customer can try again (audit NF-021). A success that arrives
     * later is not applied: it is logged for reconciliation and flagged for
     * a refund.
     */
    'processing_timeout_minutes' => (int) env('PAYMENT_PROCESSING_TIMEOUT_MINUTES', 15),

    /*
     * How long an order paid by mobile money waits for its payment
     * (tracker RM-21, RM-24). The restaurant does not see it in that time;
     * after it, `orders:expire-unpaid` cancels it and gives back its stock,
     * points and discount code. A payment still being approved on the
     * customer's phone gets until processing_timeout_minutes first.
     */
    'order_payment_timeout_minutes' => (int) env('PAYMENT_ORDER_TIMEOUT_MINUTES', 15),
];
