<?php

declare(strict_types=1);

/*
 * Only what TastyLife sets differently from the Sentry package's defaults;
 * the package merges its own file under this one.
 *
 * The release is the image tag deploy/release.sh runs (APP_VERSION), so an
 * error report says which release raised it (audit G-23) without a second
 * variable to keep in step.
 */
return [
    'release' => env('SENTRY_RELEASE', env('APP_VERSION')),

    /*
     * No request bodies in error reports (security review 13 Dec 2026).
     * The package's default ("medium") sends the JSON body of any request
     * that failed with an error - up to 10 KB, whatever send_default_pii
     * says - so a crash during sign-in, a code check or checkout sent the
     * password, the one-time code, the phone number or the address to
     * Sentry. The report keeps the route, the error and the request id
     * (X-Request-Id) to find the request in our own logs.
     */
    'max_request_body_size' => 'none',

    // Never the caller's address, cookies or signed-in user (the package's
    // default, written here so nobody turns it on by accident with an env
    // value).
    'send_default_pii' => false,
];
