<?php

declare(strict_types=1);

/*
 * Which app versions the API still serves.
 *
 * Below `minimum` the app must update before it can be used - set this when
 * a release fixes something old versions must not keep doing, or when the
 * API drops something old versions rely on. Below `latest` it may suggest an
 * update. Raise `minimum` only after the store has the new version live.
 */
return [
    'customer' => [
        'minimum' => env('CUSTOMER_APP_MINIMUM_VERSION', '1.0.0'),
        'latest' => env('CUSTOMER_APP_LATEST_VERSION', '1.0.0'),
    ],
    'driver' => [
        'minimum' => env('DRIVER_APP_MINIMUM_VERSION', '1.0.0'),
        'latest' => env('DRIVER_APP_LATEST_VERSION', '1.0.0'),
    ],
];
