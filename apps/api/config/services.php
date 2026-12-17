<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * SMS. SMS_DRIVER=africastalking sends real messages; anything else keeps
     * the simulated sender in local and testing and refuses elsewhere. See
     * docs/demo/sms-provider.md.
     */
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
    ],

    'africastalking' => [
        'username' => env('AFRICASTALKING_USERNAME', ''),
        'api_key' => env('AFRICASTALKING_API_KEY', ''),
        'sender_id' => env('AFRICASTALKING_SENDER_ID'),
        'sandbox' => (bool) env('AFRICASTALKING_SANDBOX', false),
    ],

    /*
     * Push. FCM_CREDENTIALS is the path to a Firebase service-account JSON
     * file; without it notifications are logged, not sent, and the apps rely
     * on the realtime feed alone.
     */
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS', ''),
    ],

    /*
     * Kafka, between the API and the Push Notification Service
     * (apps/push-notifications). With KAFKA_BROKERS set, notifications go to
     * the push.notifications topic and the service sends them through
     * Firebase and Huawei Push Kit; `php artisan push:results` reads back
     * dead tokens. Unset, the API sends Firebase pushes itself (or logs).
     * Needs librdkafka (Debian package librdkafka1) and FFI.
     */
    'kafka' => [
        'brokers' => array_values(array_filter(array_map('trim', explode(',', (string) env('KAFKA_BROKERS', ''))))),
        'client_id' => env('KAFKA_CLIENT_ID', 'tastylife-api'),
        'library' => env('KAFKA_LIBRARY_PATH', 'librdkafka.so.1'),
        'notifications_topic' => env('PUSH_TOPIC', 'push.notifications'),
        'results_topic' => env('PUSH_RESULTS_TOPIC', 'push.results'),
        'results_group' => env('PUSH_RESULTS_GROUP', 'tastylife-api-push-results'),
        'timeout_ms' => (int) env('KAFKA_TIMEOUT_MS', 15000),
    ],

    'push' => [
        // A notification not delivered within this is dropped as stale.
        'ttl_minutes' => (int) env('PUSH_TTL_MINUTES', 60),
    ],

    'rate_limits' => [
        'discovery_per_minute' => (int) env('RATE_LIMIT_DISCOVERY_PER_MINUTE', 120),
        'api_per_minute' => (int) env('RATE_LIMIT_API_PER_MINUTE', 120),
        // Signed-in administrators, restaurant owners and staff: a portal
        // page makes several calls (staging report, finding 7).
        'staff_per_minute' => (int) env('RATE_LIMIT_STAFF_PER_MINUTE', 600),
    ],

    /*
     * Where the portals live, so an email can link to the right page. A link
     * built from the API's own URL would send an owner to a JSON endpoint.
     */
    'portals' => [
        'owner_url' => rtrim((string) env('OWNER_PORTAL_URL', 'http://127.0.0.1:3001'), '/'),
        // The fleet portal, for courier companies (docs/fleet/README.md).
        'fleet_url' => rtrim((string) env('FLEET_PORTAL_URL', 'http://127.0.0.1:3003'), '/'),
        'admin_url' => rtrim((string) env('ADMIN_PORTAL_URL', 'http://127.0.0.1:3002'), '/'),
    ],

];
