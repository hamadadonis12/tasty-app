<?php

declare(strict_types=1);

/*
 * What the customer and driver apps read at start from GET /system/config
 * (enterprise gaps A8). Administrators change all of it on the console's
 * "App settings" page; these are the values until they do.
 *
 * - flags: the feature switches (config/features.php) the apps are told
 *   about. Only these names ever leave the server; the console can narrow
 *   or widen the list among the known flags.
 * - versions: per app and phone system, the lowest version still allowed
 *   ("minimum") and the newest in the stores ("latest"). Below the minimum
 *   the app is stopped at an update screen when "force" is true, or shows a
 *   dismissible prompt when it is false. Below the latest, a gentle prompt.
 *   The starting values are those of config/app_versions.php, so the older
 *   GET /app/version and this agree until someone changes them here.
 * - maintenance: switch an app off with a message in English and French.
 * - support: the contacts shown in the apps.
 */
return [
    'flags' => ['in-app-calls', 'mobile-money-payments', 'driver-self-signup', 'push-notifications'],

    'versions' => [
        'customer' => [
            'android' => [
                'minimum' => env('CUSTOMER_APP_MINIMUM_VERSION', '1.0.0'),
                'latest' => env('CUSTOMER_APP_LATEST_VERSION', '1.0.0'),
                'force' => true,
                'store_url' => env('CUSTOMER_APP_PLAY_URL'),
            ],
            'ios' => [
                'minimum' => env('CUSTOMER_APP_MINIMUM_VERSION', '1.0.0'),
                'latest' => env('CUSTOMER_APP_LATEST_VERSION', '1.0.0'),
                'force' => true,
                'store_url' => env('CUSTOMER_APP_APP_STORE_URL'),
            ],
        ],
        'driver' => [
            'android' => [
                'minimum' => env('DRIVER_APP_MINIMUM_VERSION', '1.0.0'),
                'latest' => env('DRIVER_APP_LATEST_VERSION', '1.0.0'),
                'force' => true,
                'store_url' => env('DRIVER_APP_PLAY_URL'),
            ],
            'ios' => [
                'minimum' => env('DRIVER_APP_MINIMUM_VERSION', '1.0.0'),
                'latest' => env('DRIVER_APP_LATEST_VERSION', '1.0.0'),
                'force' => true,
                'store_url' => env('DRIVER_APP_APP_STORE_URL'),
            ],
        ],
    ],

    'maintenance' => [
        'customer' => false,
        'driver' => false,
        'message_en' => 'TastyLife is being updated. Please try again in a few minutes.',
        'message_fr' => 'TastyLife est en cours de mise à jour. Veuillez réessayer dans quelques minutes.',
        // ISO 8601, shown as "back at"; optional.
        'until' => null,
    ],

    'support' => [
        'phone' => env('SUPPORT_PHONE'),
        'email' => env('SUPPORT_EMAIL'),
        'whatsapp' => env('SUPPORT_WHATSAPP'),
    ],

    // How long the apps and the server keep an answer before asking again.
    'cache_seconds' => (int) env('CLIENT_CONFIG_CACHE_SECONDS', 60),
];
