<?php

declare(strict_types=1);

/**
 * App integrity checks (enterprise gaps B4; docs/security/app-integrity.md).
 *
 * The apps ask the phone's system to vouch for them - Google Play Integrity
 * on Android, Apple App Attest (or the older DeviceCheck) on iPhones - and
 * send the answer here at sign-in and at checkout. This server checks it with
 * Google or Apple and remembers the verdict for that phone; the risk rules
 * (config/risk.php, "app_integrity") decide what a failed or missing check
 * leads to.
 *
 * Off until keys are set: each platform is checked only when its keys are
 * here. Without them the apps are told there is nothing to send, and the risk
 * rules ignore integrity for that platform.
 */
return [
    // How long a challenge handed to the app may be used, once.
    'challenge_seconds' => 300,

    'play' => [
        // The service account allowed to call the Play Integrity API for the
        // apps (Google Cloud console). The JSON key itself, or a path to it.
        'service_account' => env('PLAY_INTEGRITY_SERVICE_ACCOUNT'),

        // The Android package names, per app.
        'packages' => [
            'customer' => env('PLAY_INTEGRITY_CUSTOMER_PACKAGE', 'com.tastylife.customer'),
            'driver' => env('PLAY_INTEGRITY_DRIVER_PACKAGE', 'com.tastylife.driver'),
        ],

        // A phone must at least meet this. "MEETS_DEVICE_INTEGRITY" is a
        // genuine Android phone with Google Play; "MEETS_BASIC_INTEGRITY"
        // also accepts phones that are rooted or unlocked but not tampered
        // with in an obvious way.
        'device_verdict' => env('PLAY_INTEGRITY_DEVICE_VERDICT', 'MEETS_DEVICE_INTEGRITY'),

        // The app must be the one from the Play Store, not a changed copy.
        'require_play_recognized' => (bool) env('PLAY_INTEGRITY_REQUIRE_PLAY_RECOGNIZED', true),

        'token_url' => 'https://oauth2.googleapis.com/token',
        'decode_url' => 'https://playintegrity.googleapis.com/v1/%s:decodeIntegrityToken',
        'timeout_seconds' => 8,
    ],

    'apple' => [
        // The Apple developer team id, and the iOS bundle ids per app.
        'team_id' => env('APPLE_TEAM_ID'),
        'bundles' => [
            'customer' => env('APPLE_CUSTOMER_BUNDLE_ID', 'com.hagobsarkissian.tastylife'),
            'driver' => env('APPLE_DRIVER_BUNDLE_ID', 'com.tastylife.driver'),
        ],

        /*
         * App Attest. Needs only the team id and bundle ids above: the
         * check is done here, against Apple's App Attestation root
         * certificate. That file is not in the repository: download it from
         * Apple (docs/security/app-integrity.md) and point this setting at
         * it. Without a readable file App Attest stays off.
         * "production" accepts only keys made by App Store and TestFlight
         * builds; "development" also accepts Xcode builds.
         */
        'app_attest' => [
            'enabled' => (bool) env('APPLE_APP_ATTEST_ENABLED', false),
            'environment' => env('APPLE_APP_ATTEST_ENVIRONMENT', 'production'),
            'root_certificate' => env('APPLE_APP_ATTEST_ROOT_CA'),
        ],

        // DeviceCheck, for phones that cannot use App Attest. A key made in
        // the Apple developer account (a .p8 file: its text, or a path).
        'device_check' => [
            'key_id' => env('APPLE_DEVICECHECK_KEY_ID'),
            'private_key' => env('APPLE_DEVICECHECK_PRIVATE_KEY'),
            'development' => (bool) env('APPLE_DEVICECHECK_DEVELOPMENT', false),
            'timeout_seconds' => 8,
        ],
    ],
];
