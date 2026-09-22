<?php

declare(strict_types=1);

use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;

return [
    /*
     * Only /api/v1 is documented. Everything else the framework exposes - the
     * health probe aside - is internal.
     */
    'api_path' => 'api/v1',
    'api_domain' => null,

    'export_path' => 'api.json',

    'info' => [
        'version' => '1.0.0',
        'description' => <<<'MARKDOWN'
The TastyLife operations API.

Three audiences share one surface: the Driver mobile app, the Restaurant Owner
portal and the TastyLife Admin portal. Authorization is enforced here, on every
request - a client hiding a control is a courtesy, never a boundary.

## Authentication

Portals authenticate with a Sanctum session cookie; the Driver app sends
`device_name` on login and receives a bearer token. Suspension is checked on
every authenticated request rather than only at sign-in, so a suspended account
loses access immediately and the presented credential is revoked.

## Envelopes

Success is `{data, meta}`. Failure is always
`{error: {code, message, details, request_id}}`. Clients branch on `code`,
never on `message`: the codes are stable, the messages are end-user text and
may be reworded or translated. Internal exception text, SQL and stack traces
never reach a response.

## Identifiers

Every resource is addressed by a UUID. Sequential row ids are not exposed, so
a caller who can see one record cannot walk to the next.

## Idempotency

Send `Idempotency-Key` on writes that must be safe to retry - accept, decline,
stage changes, order stages, status changes and promotion mutations. A retry
with the same key and body replays the original response and is marked with an
`Idempotent-Replay: true` header. The same key with a different body is a
client bug rather than a retry and is rejected with `IDEMPOTENCY_KEY_REUSED`.

## Realtime

`GET /events?since={cursor}` is the polling fallback and the contract every
client relies on; a socket is a latency optimisation, not a second source of
truth. Events name a resource and carry identifiers - never the resource
itself - so a client refetches on receipt. That is what makes reconnection
authoritative: nothing can sit on state that stopped being true while it was
disconnected.

## What is deliberately absent

There is no endpoint by which a driver creates or assigns an offer to
themselves, no endpoint by which a restaurant browses or chooses drivers, and
no endpoint that returns a customer's handover code to the device verifying
it. Those absences are the design.
MARKDOWN,
    ],

    'ui' => [
        'title' => 'TastyLife API',
        'theme' => 'light',
        'hide_try_it' => false,
        'logo' => '',
    ],

    'servers' => null,

    'middleware' => [
        'web',
        /*
         * Documentation is restricted outside local by default.
         *
         * The document is an accurate map of the whole surface, including
         * which fields exist and which parameters are accepted. That is useful
         * to a developer and equally useful to someone probing the system, so
         * it is not published by accident.
         */
        RestrictedDocsAccess::class,
    ],

    'extensions' => [],
];
