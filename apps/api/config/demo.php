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
     * The seeded password for the demo accounts. No default (audit G-139):
     * a password written in the code is a password everyone has. The seeder
     * refuses to run without one of at least 12 characters.
     */
    'password' => env('DEMO_PASSWORD'),

    // Staging only: lets the demo seeder run on a server with an https://
    // address. Never set on production (audit G-139).
    'seed_on_this_server' => (bool) env('DEMO_SEED_ON_THIS_SERVER', false),

    /*
     * The demo endpoints answer only for orders carrying this reference
     * prefix. Without it, a local database restored from a production dump -
     * which is how people reproduce bugs - would have every delivery's
     * handover code re-issuable.
     */
    'order_reference_prefix' => env('DEMO_ORDER_REFERENCE_PREFIX', 'TL-DEMO'),
];
