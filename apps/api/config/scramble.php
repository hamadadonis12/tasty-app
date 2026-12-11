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

Four audiences share one surface: the Customer app, the Driver mobile app, the
Restaurant Owner portal and the TastyLife Admin portal. Authorization is
enforced here, on every request - a client hiding a control is a courtesy,
never a boundary.

## Authentication

Portals authenticate with a Sanctum session cookie; the mobile apps send
`device_name` on login and receive a bearer token. Customers sign in with a
one-time code sent by SMS rather than a password. Suspension is checked on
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
stage changes, order stages, status changes and promotion mutations. It is
**required** on `POST /customer/orders`: a retried order creation without a key
is a second order, so a request that arrives without one is refused rather than
quietly accepted. The key is scoped to the authenticated account, so two people
generating the same key never collide. A retry
with the same key and body replays the original response and is marked with an
`Idempotent-Replay: true` header. The same key with a different body is a
client bug rather than a retry and is rejected with `IDEMPOTENCY_KEY_REUSED`.

## Ordering

`POST /customer/cart/validate` is advisory. It prices a cart from the current
menu so the checkout screen has something to draw, and it says so in its own
`meta.advisory`. It is already stale by the time it is rendered, so
`POST /customer/orders` repeats every check - coverage, opening hours,
availability, stock, prices, the delivery fee and the points being spent -
inside the transaction that writes the order. Nothing a client sends about
money is believed: totals, fees and discounts in a request are ignored.

Refusals are named rather than lumped together, so an app can say what happened
and offer the right next step: `OUTSIDE_DELIVERY_AREA`, `BRANCH_CLOSED`,
`ITEM_UNAVAILABLE`, `PRICE_CHANGED`, `MODIFIER_SELECTION_INVALID`,
`INSUFFICIENT_LOYALTY_POINTS`, `ORDER_ALREADY_ACTIVE` and
`IDEMPOTENCY_KEY_REUSED`.

An invalid set of options is explained rather than corrected. An unknown or
deleted modifier, one belonging to a different item, the same one sent twice,
a required group left empty, or too few or too many choices from one group each
come back as a `changes` entry naming the item and the group, and the cart
cannot be ordered until the customer resolves it. Nothing is silently dropped
or substituted: that would mean sending someone food they did not choose at a
price they were never shown.

A customer may have a few orders on the way at once (`orders.max_active_per_customer`,
3 by default). One more is refused with `ORDER_ALREADY_ACTIVE`, which carries
the newest live order and the list of them so the app can offer to open them;
`POST /customer/cart/validate` reports the same thing beforehand as a
`changes` entry of type `active_order_limit`. Orders for later do not count
until they go to the restaurant. A repeated Confirm is never a second order:
the Idempotency-Key returns the first.

Points are earned only once an order has been confirmed delivered by the
backend, never at checkout, and never more than once per order.

## Delivery fees are a demo placeholder

`delivery_fee_centimes` is computed from H3 hexagon ring distance between the
branch and the address, multiplied by a configured rate. It is **not** road
distance, travel time or a quote from a routing provider - it ignores the
river, one-way streets and traffic, so a branch across the water can price the
same as one down the road. Responses carry
`delivery_fee_basis: "h3_grid_rings_demo_placeholder"` so no client can present
it as a fare. Replace it with a real routing or pricing provider before anyone
is charged one of these numbers.

## The handover code

One endpoint returns a handover code in plaintext:
`POST /customer/orders/{order}/handover-code`, and only to the customer whose
order it is. Each call rotates the code and invalidates the previous one; only
the Argon2id hash is stored, and the request is audited without the digits.

The driver's app never receives it. It submits what the customer read out and
the server decides - the device doing the verifying does not hold the answer,
which was exactly the weakness of the hard-coded PIN this replaced. The code
appears in no tracking response, no order response, no driver endpoint and no
audit entry, and `GET` on the same path reports only whether one can be issued
yet.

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
