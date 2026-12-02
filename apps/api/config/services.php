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

    'rate_limits' => [
        'discovery_per_minute' => (int) env('RATE_LIMIT_DISCOVERY_PER_MINUTE', 120),
        'api_per_minute' => (int) env('RATE_LIMIT_API_PER_MINUTE', 120),
    ],

    /*
     * Where the portals live, so an email can link to the right page. A link
     * built from the API's own URL would send an owner to a JSON endpoint.
     */
    'portals' => [
        'owner_url' => rtrim((string) env('OWNER_PORTAL_URL', 'http://127.0.0.1:3001'), '/'),
        'admin_url' => rtrim((string) env('ADMIN_PORTAL_URL', 'http://127.0.0.1:3002'), '/'),
    ],

];
