# TastyLife partner API and webhooks

> A restaurant's till that takes orders, accepts them and sends its menu uses
> the **POS integration API** instead: [docs/integrations/pos-api.md](../integrations/pos-api.md).
> It runs on the same keys and the same webhook sender described here.

Tracker G-126 (#58). For partners - a restaurant's till or kitchen screen, an
accounting tool, a delivery aggregator - that need TastyLife orders and menus
in their own system.

Two parts:

- a small **read-only REST API** under `/api/v1/partner`, authenticated by an
  API key;
- **webhooks**: TastyLife calls your HTTPS address when something happens to
  an order, a delivery or a payment.

Everything a partner sees is limited to the restaurants its app was given by
TastyLife (or the whole platform, for apps the operator runs itself). Another
restaurant's order answers `404`, exactly like an order that does not exist.
No customer names, phone numbers or addresses are sent by either part.

## Getting access

A TastyLife administrator creates your **partner app** in the admin console
(Partners): its name, its **scopes** and its restaurants. Then:

- **API keys** are created there. A key looks like
  `tlp_3k9x0aa1b2c3_<40 characters>` and is shown **once**, when it is
  created or rotated. TastyLife keeps only a hash of it; a lost key cannot be
  shown again, only replaced. Keys can be revoked at once, rotated (the old
  one stops at once, or after a grace period of up to 7 days so you can
  switch without an outage), and given an expiry date.
- **Webhook endpoints** are added there too: an `https://` address and the
  event types it wants. Each endpoint has its own **signing secret**
  (`whsec_...`), also shown once, which can be rotated.

| Scope | Lets the key read |
|---|---|
| `orders:read` | `GET /partner/orders`, `GET /partner/orders/{id}` |
| `menu:read` | `GET /partner/restaurants`, `GET /partner/restaurants/{id}/menu` |
| `pos:integrate` | A POS provider: the POS integration API for the locations connected to it ([pos-api.md](../integrations/pos-api.md)). Gives no access to the read API above; such an app may have no restaurants of its own |

## Calling the API

```
GET https://api.tastylife.cd/api/v1/partner/orders
Authorization: Bearer tlp_3k9x0aa1b2c3_...
Accept: application/json
```

`X-Api-Key: tlp_...` works too. Every answer uses the same envelope as the
rest of the TastyLife API: `{"data": ..., "meta": {...}}`, or on failure
`{"error": {"code", "message", "details", "request_id"}}`. Amounts are whole
**centimes** (hundredths) of the order's `currency` (`CDF` or `USD`). Times
are ISO 8601 with an offset.

| Status | `error.code` | Meaning |
|---|---|---|
| 401 | `UNAUTHENTICATED` | No key, a wrong key, or a revoked or expired one, or the app is switched off |
| 403 | `FORBIDDEN` | The key's app does not have the scope this endpoint needs |
| 404 | `NOT_FOUND` | No such order or restaurant - or not one of yours |
| 422 | `VALIDATION_FAILED` | A filter is not valid; `details` says which |
| 429 | `RATE_LIMITED` | Too many requests: wait for `Retry-After` seconds |

**Rate limit.** 120 requests a minute per key (the operator can change it),
with `X-RateLimit-Limit`, `X-RateLimit-Remaining` and, when refused,
`Retry-After` headers. Only requests made with the key itself count against
it. Requests whose key is refused (`401`) are limited per network address,
30 a minute: an address that keeps sending wrong, revoked or expired keys is
answered `429` for a minute, whatever key it sends. Use webhooks to learn
about changes, and the API to fetch details or to catch up; do not poll
every second.

### `GET /partner/orders`

Orders of your restaurants, the most recently changed first.

| Query | |
|---|---|
| `restaurant_id` | Only this restaurant (its id from `/partner/restaurants`) |
| `status` | `placed`, `accepted`, `preparing`, `ready`, `dispatched`, `picked_up`, `delivered`, `cancelled`... |
| `updated_since` | Only orders changed at or after this time (ISO 8601) |
| `per_page` | 1-100, default 25 |
| `cursor` | The `meta.next_cursor` of the previous page |

```json
{
  "data": [{
    "id": "0b9c...", "reference": "TL-7K2Q9D", "status": "preparing",
    "fulfilment": "delivery", "restaurant_id": "6f1e...", "branch_id": "a81d...",
    "branch_name": "Gombe", "currency": "CDF",
    "items": [{"name": "Lab Classic", "quantity": 2, "unit_price_centimes": 850000,
               "line_total_centimes": 1700000, "notes": null,
               "modifiers": [{"name": "Cheese", "price_delta_centimes": 50000}]}],
    "subtotal_centimes": 1700000, "delivery_fee_centimes": 200000,
    "busy_fee_centimes": 50000, "small_order_fee_centimes": 0, "tax_centimes": 0,
    "discount_centimes": 0, "total_centimes": 1950000, "payment_method": "cash",
    "delivery_stage": "toRestaurant",
    "placed_at": "2026-12-08T11:02:10+00:00", "updated_at": "2026-12-08T11:09:44+00:00"
  }],
  "meta": {"per_page": 25, "next_cursor": "eyJ1cGRhdGVkX2F0Ij...", "request_id": "..."}
}
```

`next_cursor` is `null` on the last page. `delivery_stage` is the stage of
the delivery in progress, or `null` when there is none (not dispatched yet,
or finished).

### `GET /partner/orders/{id}`

One order, in the same shape.

### `GET /partner/restaurants`

The restaurants your key may read: `id`, `name`, `currency`.

### `GET /partner/restaurants/{id}/menu`

```json
{
  "data": {
    "restaurant": {"id": "6f1e...", "name": "Burger Lab", "currency": "CDF"},
    "branches": [{"id": "a81d...", "name": "Gombe", "status": "active"}],
    "categories": [{
      "id": "...", "name": "Burgers",
      "items": [{
        "id": "...", "name": "Lab Classic", "description": "...", "price_centimes": 850000,
        "option_groups": [{"id": "...", "name": "Extras", "min_select": 0, "max_select": 2,
          "options": [{"id": "...", "name": "Cheese", "price_delta_centimes": 50000}]}],
        "availability": {"a81d...": "available"},
        "branch_prices": {"a81d...": 900000}
      }]
    }]
  }
}
```

`availability` is per branch: `available`, `out_of_stock_until_open` or
`hidden`. A branch that does not sell the menu a dish is on shows it as `hidden`.
`branch_prices` lists only the branches that sell the dish at their own price; every other branch
charges `price_centimes`.

## Webhooks

### What is sent

A partner's view of the events TastyLife records about orders. Each body is
described by a JSON Schema in [`docs/api/partner-events`](partner-events),
named by its `schema` field: `partner.order.placed.v1` is
`partner-events/partner.order.placed.v1.schema.json`, and
`partner.envelope.v1.schema.json` describes what every body shares.

Partners get less than TastyLife's internal events (`docs/events`, which are
not a partner contract): no `request_id`, nothing that identifies a person -
no customer id, no driver id, and of the `actor` who made a change only its
`type` (`user`, `system`, `driver`, `admin`), never who - and nothing about
the driver's pay. Only the fields the partner schemas list are sent.

All of them are about orders, so an endpoint can only subscribe to them when
its app has the `orders:read` scope (an app that loses the scope stops
receiving them, including what was already queued):

| Event type | `schema` | When | `data` |
|---|---|---|---|
| `order.placed` | `partner.order.placed.v1` | A customer placed an order | `order_id`, `reference`, `branch_id`, `restaurant_id`, `currency`, the amounts (`subtotal_centimes`, `delivery_fee_centimes`, `busy_fee_centimes`, `small_order_fee_centimes`, `tax_centimes`, `tax_inclusive`, `discount_centimes`, `total_centimes`, `tip_centimes`), `items`, `placed_at`, `scheduled_for` |
| `order.status_changed` | `partner.order.status_changed.v1` | Accepted, preparing, ready, dispatched, picked up, delivered or cancelled | `order_id`, `reference`, `branch_id`, `from`, `to`, `cancellation_code`, `actor.type` |
| `delivery.created` | `partner.delivery.created.v1` | A delivery was opened (first dispatch or a reassignment) | `delivery_id`, `order_id`, `stage` |
| `delivery.assigned` | `partner.delivery.assigned.v1` | A driver took the delivery (which driver is not sent) | `delivery_id`, `order_id` |
| `delivery.stage_changed` | `partner.delivery.stage_changed.v1` | Every delivery stage, including cancelled and reassigned | `delivery_id`, `order_id`, `from`, `to`, `actor.type` |
| `payment.status_changed` | `partner.payment.status_changed.v1` | A payment started or changed status | `payment_id`, `order_id`, `from`, `to`, `provider`, `method`, `amount_centimes`, `currency`, `purpose` |

Each is a `POST` to your address with a JSON body:

```json
{
  "schema": "partner.order.status_changed.v1",
  "envelope": 1,
  "id": "a6f0...",
  "type": "order.status_changed",
  "version": 1,
  "occurred_at": "2026-12-08T11:09:44.120Z",
  "aggregate": {"type": "order", "id": "0b9c..."},
  "data": {"order_id": "0b9c...", "reference": "TL-7K2Q9D", "branch_id": "a81d...",
           "from": "accepted", "to": "preparing", "cancellation_code": null,
           "actor": {"type": "user"}}
}
```

Read `schema` first and ignore schemas you do not know: new event types and
new optional fields in `data` can appear without notice (they are added to
the schemas first); anything else is a new version (`...v2`).

### Headers

| Header | |
|---|---|
| `Content-Type` | `application/json` |
| `User-Agent` | `TastyLife-Webhooks/1` |
| `TastyLife-Signature` | `t=<unix seconds>,v1=<hex HMAC-SHA256>` - see below |
| `TastyLife-Event-Id` | The event's `id`. The same event can arrive more than once: ignore repeats by this id |
| `TastyLife-Event-Type` | The event's `type`, to filter without parsing |
| `TastyLife-Delivery-Id` | This attempt's delivery record, for support questions |

### Checking the signature

The signature is an HMAC-SHA256, keyed with the endpoint's signing secret,
of the timestamp, a full stop, and the **raw** request body - exactly the
bytes received, before any JSON parsing:

```
signed  = t + "." + body
v1      = hex(hmac_sha256(secret, signed))
```

Check it, in constant time, before trusting anything in the request, and
refuse a timestamp more than 5 minutes from your clock (it stops an old
request being sent to you again).

```php
[$t, $v1] = sscanf($request->header('TastyLife-Signature'), 't=%d,v1=%s');
$expected = hash_hmac('sha256', $t.'.'.$request->getContent(), $secret);
$fresh = abs(time() - $t) <= 300;
$valid = $fresh && hash_equals($expected, (string) $v1);
```

```js
const [, t, v1] = header.match(/^t=(\d+),v1=([0-9a-f]{64})$/);
const expected = crypto.createHmac('sha256', secret).update(`${t}.${rawBody}`).digest('hex');
const valid = Math.abs(Date.now() / 1000 - Number(t)) <= 300
  && crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(v1));
```

When the secret is rotated, requests are signed with the new secret from the
next attempt on.

### Answering, retries and switching off

- Answer with any **2xx** within **5 seconds**. Do the work afterwards (put
  the event on your own queue); a slow answer counts as a failure.
- Anything else - another status, a timeout, a refused connection - is tried
  again later, waiting longer each time: 30 s, 1 min, 2 min, 4 min ... up to
  6 hours between tries, **10 tries** in all. Redirects are not followed.
- Several partners are sent to at once, but one address never gets two
  requests at once, and a delivery is never sent by two workers at once. An
  address that fails is not tried again in the same round, so one slow
  partner does not hold up the others.
  (How: a worker holds a database lock on each address it is sending to,
  and another worker skips that address until the next round; a delivery
  is leased to one worker, and the lease is renewed just before its request
  goes out, after the slow part - looking up your server's name. Delivery
  is still at least once, see below: ignore repeats by `TastyLife-Event-Id`.)
- When TastyLife switches a partner app off, nothing more is sent to it,
  including retries of events already queued.
- When TastyLife takes a scope or a restaurant away from your app, events
  already queued or waiting to be retried that the app may no longer
  receive are not sent: the delivery log shows them as given up, with why.
  The scope and the restaurant are checked again before every try.
- An endpoint that fails **20 tries in a row** is switched off; the console
  shows when and why. An administrator switches it back on, and can send any
  logged event again.
- An event is sent within seconds of happening. After a long interruption
  on TastyLife's side, events more than an hour old are not sent at all:
  catch up with `GET /partner/orders?updated_since=...`.
- Delivery is **at least once**, and usually in order for one order. Use the
  event `id` to ignore repeats and `occurred_at` to ignore an older state
  arriving after a newer one; fetch the order from the API when in doubt.
- The console keeps a log of every delivery (status, attempts, the last
  answer code or error, how long it took) for 30 days.

### Addresses that are refused

Webhook addresses must be `https://`, without a user name or password, and on
the public internet. TastyLife resolves the host name and refuses it if any
address it points at is private, loopback, link-local (including cloud
metadata addresses), carrier-grade NAT, multicast or reserved, in IPv4 or
IPv6 (including IPv6 forms that carry an IPv4 address: IPv4-compatible,
-mapped and -translated, NAT64, 6to4 and Teredo, and site-local). It then
connects to the address it checked, never through a proxy, so a name that changes its
answer between the check and the request cannot be used to reach TastyLife's
own network. The check runs when the address is saved and again before every
request.

## For operators

- `PARTNER_WEBHOOKS_ENABLED=true` turns sending on. It also turns on the
  domain-event outbox where Kafka is not configured (`events.outbox.enabled`).
  Without it, endpoints can be set up and nothing is sent.
- Events older than `PARTNER_WEBHOOK_MAX_EVENT_AGE_MINUTES` (60) when the
  sender reads them are marked read and not sent: switching webhooks on, or a
  sender that was down for long, does not send partners a backlog of old
  events. While webhooks are on, the outbox keeps an event until the sender
  has read it, however long ago Kafka took it.
- `php artisan partners:webhooks` sends them; it runs as the
  `partner-webhooks` service in `deploy/compose.yml`, and once a minute from
  the scheduler as a safety net. Several copies are safe.
- Settings in `config/partners.php`: timeout, tries, waits, the failure count
  that switches an endpoint off, how many endpoints are sent to at once
  (`PARTNER_WEBHOOK_CONCURRENCY`, 8), the API rate limit, and how long the
  log is kept. A round sends at most `PARTNER_WEBHOOK_BATCH_SIZE` (100)
  deliveries, in waves of one per endpoint that each last at most the
  timeout; the scheduler's once-a-minute round runs in the background, so it
  never holds up the other scheduled tasks.
- The permission `admin.partner.manage` (administrators have it) opens the
  console's Partners page. Every change - apps, keys, endpoints, secrets,
  resends - is in the audit log; keys and secrets never are.

### POS integrations (operators)

- POS events go out through the same sender (`partners:webhooks`) and need
  `PARTNER_WEBHOOKS_ENABLED=true`; without it, connected kitchens are told in
  their portal and take every order there.
- Settings in `config/pos.php`: when the kitchen portal rings for an order the
  POS did not take (`POS_FALLBACK_AFTER_SECONDS`, 60;
  `POS_ACCEPT_ALERT_AFTER_SECONDS`, 180), how old a new order may be and
  still be sent (`POS_MAX_ORDER_AGE_MINUTES`, 30), the POS API's limits, and
  menu images.
- Menu pushes run on the queue (`RunPosMenuImport`): the queue worker must be
  running.
- Sandbox credentials for a POS company: admin console, POS integrations,
  "Create sandbox credentials", or `php artisan pos:sandbox-issue "<partner
  app name or id>" [--branch=<id>] [--webhook-url=https://...]
  [--postman=/path/outside/git.json]`. The demo restaurant can be made ahead
  with `php artisan db:seed --class=PosSandboxSeeder`.
- The published OpenAPI document for POS companies is cut from `api.json`:
  `node scripts/pos-openapi.mjs` after `artisan scramble:export`.
