<?php

declare(strict_types=1);

/**
 * Demo affordances.
 *
 * The demo needs a tester to be able to read the customer's handover code and
 * the OTP, but neither may leak through the Driver API - that would recreate
 * exactly the weakness the hashing removes. They are exposed only through
 * admin-authenticated, audited endpoints, and only while this flag is on.
 */
return [

    'endpoints_enabled' => (bool) env('DEMO_ENDPOINTS_ENABLED', false),

    /*
     * The seeded password for every demo account. A visibly demo-only value,
     * overridable from local env. Never populate this with a real credential
     * and never commit a filled .env.
     */
    'password' => env('DEMO_PASSWORD', 'tastylife-demo-only'),
];
