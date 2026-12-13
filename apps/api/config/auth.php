<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],

        /*
         * Invitations for owners and staff created by somebody else.
         *
         * Three days rather than an hour: the person invited did not ask for
         * this email and may not open it the same day. Their own table, so a
         * reset request cannot overwrite an unopened invitation.
         */
        'invites' => [
            'provider' => 'users',
            'table' => 'account_invitation_tokens',
            'expire' => 60 * 24 * 3,
            'throttle' => 0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Two-factor sign-in
    |--------------------------------------------------------------------------
    |
    | Whether administrators must have two-factor turned on to use the admin
    | console. On by default everywhere but local and testing, where the
    | demo and its scripts sign in with a password alone.
    |
    */

    /*
     * Mandatory for every administrator on staging and production (staging
     * report, security checks): the setting can switch it off only in local
     * and testing, where the demo and its scripts sign in with a password
     * alone. Elsewhere TWO_FACTOR_REQUIRED_FOR_ADMINS=false is ignored, and so
     * is a grace period: an administrator without it sets it up at their
     * next sign-in, before the console opens.
     */
    'two_factor' => [
        'required_for_admins' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? (bool) env('TWO_FACTOR_REQUIRED_FOR_ADMINS', false)
            : true,

        // Days an administrator has to turn it on, counted from
        // enforced_from or the account's creation, whichever is later
        // (audit G-69). 0: required at once. See TwoFactorPolicy. Only in
        // local and testing (above).
        'admin_grace_days' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? (int) env('TWO_FACTOR_ADMIN_GRACE_DAYS', 0)
            : 0,
        'enforced_from' => (string) env('TWO_FACTOR_ENFORCED_FROM', ''),
    ],

];
