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
];
