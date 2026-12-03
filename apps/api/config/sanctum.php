<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    /*
     * SANCTUM_STATEFUL_DOMAINS when set. Otherwise the hosts of the two
     * portal addresses (OWNER_PORTAL_URL, ADMIN_PORTAL_URL), plus localhost
     * outside production (audit NF-078). A production server whose list
     * still names localhost fails ops:check-origins and its containers do
     * not start.
     */
    'stateful' => array_values(array_unique(array_filter(array_map('trim', explode(',', (string) env(
        'SANCTUM_STATEFUL_DOMAINS',
        implode(',', array_merge(
            array_map(
                fn (string $url): string => (string) parse_url($url, PHP_URL_HOST).(parse_url($url, PHP_URL_PORT) ? ':'.parse_url($url, PHP_URL_PORT) : ''),
                [(string) env('OWNER_PORTAL_URL', 'http://127.0.0.1:3001'), (string) env('ADMIN_PORTAL_URL', 'http://127.0.0.1:3002')],
            ),
            env('APP_ENV', 'production') === 'production'
                ? []
                : ['localhost', 'localhost:3001', 'localhost:3002', '127.0.0.1', '127.0.0.1:8000', '::1'.Sanctum::currentApplicationUrlWithPort()],
        )),
    )))))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    /*
     * Thirty days, in minutes.
     *
     * Tokens never expired, so a phone sold or lost a year ago still carried
     * a working session. Thirty days keeps a customer signed in through normal
     * use while putting a ceiling on a forgotten one; expired rows are cleared
     * daily by sanctum:prune-expired.
     */
    'expiration' => env('SANCTUM_TOKEN_EXPIRATION', 60 * 24 * 30),

    /*
     * How long a token row is kept in the cache instead of being read from
     * the database on every request (audit G-90). Signing out, revoking,
     * suspending and changing a password forget it at once, so this only
     * bounds how long an unchanged token is trusted from the cache. 0 reads
     * the database every time.
     */
    'token_cache_seconds' => (int) env('SANCTUM_TOKEN_CACHE_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
