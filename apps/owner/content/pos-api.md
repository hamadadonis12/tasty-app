# TastyLife POS integration API

**Version 1** · For POS companies, kitchen-display vendors and ordering
aggregators (such as Deliverect) that connect a restaurant's till to TastyLife.

TastyLife is a food delivery and pickup platform in Kinshasa. With this API, a
TastyLife order arrives in the restaurant's till the moment it is placed; the
till accepts it, says how long it will take, moves it through the kitchen,
pauses dishes that ran out, sets busy mode, and keeps the restaurant's
TastyLife menu in step with its own.

- [Quick start in 5 steps](#quick-start-in-5-steps)
- [How it fits together](#how-it-fits-together)
- [Environments: sandbox and production](#environments-sandbox-and-production)
- [Authentication](#authentication)
- [Requests and answers](#requests-and-answers)
- [Idempotency: retrying safely](#idempotency-retrying-safely)
- [Webhooks: events TastyLife sends you](#webhooks-events-tastylife-sends-you)
- [Checking the signature](#checking-the-signature) (Node, PHP, Python, C#)
- [Events](#events) with examples
- [Endpoints](#endpoints)
- [Menu push](#menu-push)
- [When the POS is down](#when-the-pos-is-down)
- [Errors](#errors)
- [Rate limits](#rate-limits)
- [Versioning and deprecation](#versioning-and-deprecation)
- [Go-live checklist](#go-live-checklist)
- [Changelog](#changelog)

Tools: a Postman collection and environment in
[`postman/`](postman), and the OpenAPI document
[`pos-openapi.json`](pos-openapi.json) (also in the full API document under the
tag **POS integration**). How Deliverect does the same things, and where we
differ: [pos-research.md](pos-research.md).

---

## Quick start in 5 steps

**1. Get sandbox credentials.** Ask your TastyLife contact. They make them in
the admin console ("Create sandbox credentials") or with
`php artisan pos:sandbox-issue "<your company>"`, and send you four values,
shown once:

| | Example |
|---|---|
| Base URL | `https://api.tastylife.cd/api/v1` |
| Location id | `4f7c2a9e-1b3d-4c5e-9f60-7a8b9c0d1e2f` |
| API key | `tlp_k3x9aa1b2c3d_8Hs...` (52 characters) |
| Webhook signing secret | `whsec_Qm2...` |

Import [`postman/TastyLife-POS-API.postman_collection.json`](postman/TastyLife-POS-API.postman_collection.json)
and the environment file they send you (or
[`postman/TastyLife-POS-Sandbox.postman_environment.json`](postman/TastyLife-POS-Sandbox.postman_environment.json)
filled in by hand).

**2. Check the key.**

```bash
curl https://api.tastylife.cd/api/v1/pos/locations/$LOCATION \
  -H "Authorization: Bearer $API_KEY"
```

```json
{
  "data": {
    "location_id": "4f7c2a9e-1b3d-4c5e-9f60-7a8b9c0d1e2f",
    "environment": "sandbox",
    "status": "active",
    "auto_accept": false,
    "external_location_id": null,
    "branch": {"name": "Sandbox kitchen", "restaurant": "TastyLife POS Sandbox", "currency": "CDF", "timezone": "Africa/Kinshasa"},
    "store": {"status": "open", "opens_at": null, "busy": null, "paused_until": null},
    "events": ["order.created", "order.updated", "order.cancelled", "courier.assigned", "courier.arrived", "courier.picked_up", "store.status_changed"]
  },
  "meta": {"request_id": "9b2f..."}
}
```

**3. Give TastyLife your webhook address** (an `https://` address on the
public internet). In the sandbox your TastyLife contact enters it; in
production the restaurant enters it in its portal. Check every request's
signature with the signing secret ([how](#checking-the-signature)) and answer
`2xx` within 5 seconds.

**4. Receive an order and accept it.** Make a test order yourself (sandbox
only):

```bash
curl -X POST https://api.tastylife.cd/api/v1/pos/locations/$LOCATION/sandbox/orders \
  -H "Authorization: Bearer $API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"fulfilment": "delivery"}'
```

You receive `order.created`, as for a real order; accept it:

```bash
curl -X POST https://api.tastylife.cd/api/v1/pos/locations/$LOCATION/orders/$ORDER/accept \
  -H "Authorization: Bearer $API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"prep_minutes": 15, "pos_order_id": "R-1001"}'
```

then move it: `POST .../orders/$ORDER/status` with `{"status": "preparing"}`,
then `{"status": "ready"}`. Each change comes back to you as `order.updated`.

**5. Push your menu as a dry run**, read the diff, then push it for real:

```bash
curl -X POST "https://api.tastylife.cd/api/v1/pos/locations/$LOCATION/menu?dry_run=true" \
  -H "Authorization: Bearer $API_KEY" -H "Content-Type: application/json" \
  -d @menu.json
# 202 {"data": {"id": "...", "status": "queued", "status_url": "..."}}
curl "$STATUS_URL" -H "Authorization: Bearer $API_KEY"
```

When it all works, go through the [go-live checklist](#go-live-checklist).

---

## How it fits together

```
 Customer app ──order──▶ TastyLife ──webhook (signed)──▶ your POS
                             ▲                               │
                             └──── POS API (partner key) ────┘
                                accept · refuse · preparing · ready
                                busy · pause · snooze · menu push
```

- **You** are a *POS provider*: a partner app in TastyLife with the
  `pos:integrate` scope. TastyLife creates it for you.
- A **location** is one restaurant branch connected to your POS. Its id (a
  UUID) is in every API path. A TastyLife administrator creates the
  connection; the **restaurant switches it on** in its portal (Integrations),
  makes an API key there and enters your webhook address. Until it is on, you
  can read the location but not change anything (403
  `connection_not_active`).
- One location, one POS: a branch has at most one production connection.
- The kitchen portal still shows every order. With your POS connected and
  working it does not ring; if you do not take an order, it does
  ([When the POS is down](#when-the-pos-is-down)).

## Environments: sandbox and production

Both live on the same server and base URL; **the location decides**. Every
event says which (`"environment": "sandbox"` or `"production"`), and so does
`GET /pos/locations/{location}`.

| | Sandbox location | Production location |
|---|---|---|
| Restaurant | The demo restaurant "TastyLife POS Sandbox" (never shown to customers), or a test branch | A real restaurant branch |
| Orders | Made up: you make them with `POST /sandbox/orders` (or TastyLife does, "Simulate order" in the admin console). Not real orders: no kitchen, customer or driver sees them | Real customers' orders |
| Accept, refuse, statuses | Work the same, change only the made-up order, and send you `order.updated` / `order.cancelled` | Change the real order |
| Busy, pause, store status | Checked and answered, and sent back as `store.status_changed`; nothing changes for customers | Change what customers see |
| Snooze | Checked and answered (`"applied": false`) | Applied |
| Menu push | **Always a dry run**: you get the diff, nothing changes | Applied (or a dry run if you ask) |
| Switching on | On from the start | The restaurant switches it on |

The demo restaurant's menu carries POS ids you can snooze and reference:
`CAT-BURGERS`, `CAT-DRINKS`, `PLU-1001` (Classic burger), `PLU-1002`
(Chicken burger), `PLU-2001` (Ginger juice), option group `GRP-EXTRAS` with
`OPT-CHEESE` and `OPT-BACON`.

## Authentication

Every call carries a partner API key:

```
Authorization: Bearer tlp_k3x9aa1b2c3d_8Hs2...
```

(`X-Api-Key: tlp_...` works too.) There are two kinds of key:

- a **location key**, made by the restaurant in its portal (or by TastyLife
  for the sandbox): it works for that one location only. This is the usual
  kind.
- a **provider key**, made by TastyLife for your company: it works for every
  location connected to your POS. For aggregators that manage many
  restaurants.

A key is shown once, when it is made. TastyLife keeps only a hash; a lost key
cannot be shown again, only replaced. Keys can be replaced (the old one keeps
working for up to 7 days so you can switch without an outage) and stopped at
once. A location key never opens other parts of the TastyLife API.

A location that is not your key's answers `404`, exactly like one that does
not exist.

## Requests and answers

- JSON in, JSON out: `Content-Type: application/json`, `Accept: application/json`.
- Success: `{"data": ..., "meta": {...}}`. Failure:
  `{"error": {"code", "message", "details", "request_id"}}`. Branch on
  `code`, never on `message` (it is for people and may be translated).
- Amounts are whole **centimes** of the order's `currency` (`CDF` or `USD`):
  `850000` is 8 500 FC.
- Times are ISO 8601 with an offset (`2026-12-12T11:02:10+00:00`). Times you
  send without an offset are read as UTC.
- Ids are UUIDs. Your own ids (`pos_order_id`, PLUs) are free text up to 100
  characters.
- Send `Accept-Language: fr` for French messages.

## Idempotency: retrying safely

Send an `Idempotency-Key` header (any unique string up to 191 characters, a
UUID is ideal) on every `POST`, `PUT`, `PATCH` and `DELETE`. If the network
fails and you send the same request again with the same key:

- you get the first answer again, with `Idempotent-Replay: true`, and nothing
  happens twice;
- the same key with a **different** request is refused: `409
  IDEMPOTENCY_KEY_REUSED`;
- a retry while the first is still running: `409 REQUEST_IN_PROGRESS` with
  `Retry-After: 1`.

Keys are remembered for 24 hours per location. Only successful answers are
kept: after an error, fix the cause and retry with the same key.

Even without a key, repeating a change that already happened is not an error:
accepting an accepted order answers with the order as it is.

## Webhooks: events TastyLife sends you

Each event is a `POST` of JSON to your address:

| Header | |
|---|---|
| `Content-Type` | `application/json` |
| `User-Agent` | `TastyLife-Webhooks/1` |
| `TastyLife-Signature` | `t=<unix seconds>,v1=<hex HMAC-SHA256>` ([check it](#checking-the-signature)) |
| `TastyLife-Event-Id` | The event's `id`. The same event can arrive twice: ignore repeats by this id |
| `TastyLife-Event-Type` | The event's `type` |
| `TastyLife-Delivery-Id` | This delivery, for support questions |

Every body has the same envelope:

```json
{
  "schema": "pos.order.created.v1",
  "id": "a6f0c1d2-...",
  "type": "order.created",
  "version": 1,
  "occurred_at": "2026-12-12T11:02:10.512Z",
  "location_id": "4f7c2a9e-1b3d-4c5e-9f60-7a8b9c0d1e2f",
  "environment": "production",
  "data": { ... }
}
```

**Answering.** Answer any `2xx` within **5 seconds**, then do the work (put
the event on your own queue). Anything else - another status, a timeout, a
refused connection, a redirect (redirects are not followed) - is a failure.

**Retries.** A failed event is tried again, waiting longer each time: 30 s,
1 min, 2 min, 4 min, ... up to 6 hours between tries, **10 tries** in all
(about 4 hours). Then it is given up ("dead"); the restaurant and TastyLife
see it in the delivery log and can send it again.

**Order.** Events about one order are sent **in the order they happened**: a
later event waits while an earlier one is being retried. Events about
different orders do not wait for each other. Your address never receives two
requests at once.

**Repeats and late events.** Delivery is *at least once*: use `id` to ignore
repeats and `occurred_at` to ignore an older state arriving after a newer
one. When in doubt, read the order: `GET .../orders/{order}`.

**Old orders.** A new order your address could not take within 30 minutes is
not sent any more: by then the kitchen has it in the portal.

**Switching off.** An address that fails **20 times in a row** is switched off;
the restaurant's portal says so, every new order rings in the kitchen, and
saving the address again (or "Send a test") switches it back on. Nothing is
sent while the restaurant or TastyLife has switched the connection off.

**Addresses refused.** Only `https://`, no user name or password in the
address, and only on the public internet: TastyLife refuses addresses that
resolve to private, loopback, link-local, carrier-grade NAT, multicast or
reserved ranges (IPv4 and IPv6), checks again before every request, and
connects to the address it checked.

**Choosing events.** The restaurant chooses which events you get. A test
event (`test.ping`) can always be sent from the portal or the console.

## Checking the signature

The signature is an HMAC-SHA256, keyed with your signing secret, of the
timestamp, a full stop, and the **raw** request body - exactly the bytes
received, before any JSON parsing:

```
signed   = t + "." + raw_body
expected = hex(hmac_sha256(secret, signed))
```

Compare in constant time, and refuse a timestamp more than 5 minutes from your
clock (it stops an old request being sent to you again). When the secret is
rotated, requests are signed with the new secret from the next attempt on.

**Node.js**

```js
import crypto from "node:crypto";

// Use the raw body: express.raw({ type: "application/json" }), not express.json().
export function verifyTastyLife(rawBody, header, secret, toleranceSeconds = 300) {
  const match = /^t=(\d+),v1=([0-9a-f]{64})$/.exec(header ?? "");
  if (!match) return false;
  const [, t, v1] = match;
  if (Math.abs(Date.now() / 1000 - Number(t)) > toleranceSeconds) return false;
  const expected = crypto.createHmac("sha256", secret).update(`${t}.${rawBody}`).digest("hex");
  return crypto.timingSafeEqual(Buffer.from(expected, "hex"), Buffer.from(v1, "hex"));
}
```

**PHP**

```php
function verify_tastylife(string $rawBody, string $header, string $secret, int $tolerance = 300): bool
{
    if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1) {
        return false;
    }
    [, $t, $v1] = $m;
    if (abs(time() - (int) $t) > $tolerance) {
        return false;
    }
    $expected = hash_hmac('sha256', $t.'.'.$rawBody, $secret);

    return hash_equals($expected, $v1);
}

// $rawBody = file_get_contents('php://input');
// $header  = $_SERVER['HTTP_TASTYLIFE_SIGNATURE'] ?? '';
```

**Python**

```python
import hashlib, hmac, re, time

def verify_tastylife(raw_body: bytes, header: str, secret: str, tolerance: int = 300) -> bool:
    match = re.fullmatch(r"t=(\d+),v1=([0-9a-f]{64})", header or "")
    if not match:
        return False
    t, v1 = match.group(1), match.group(2)
    if abs(time.time() - int(t)) > tolerance:
        return False
    expected = hmac.new(secret.encode(), t.encode() + b"." + raw_body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, v1)

# Flask: verify_tastylife(request.get_data(), request.headers.get("TastyLife-Signature"), SECRET)
```

**C#**

```csharp
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;

public static bool VerifyTastyLife(string rawBody, string header, string secret, int toleranceSeconds = 300)
{
    var match = Regex.Match(header ?? "", "^t=(\\d+),v1=([0-9a-f]{64})$");
    if (!match.Success) return false;
    var t = match.Groups[1].Value;
    var v1 = match.Groups[2].Value;
    if (Math.Abs(DateTimeOffset.UtcNow.ToUnixTimeSeconds() - long.Parse(t)) > toleranceSeconds) return false;

    using var hmac = new HMACSHA256(Encoding.UTF8.GetBytes(secret));
    var expected = Convert.ToHexString(hmac.ComputeHash(Encoding.UTF8.GetBytes($"{t}.{rawBody}"))).ToLowerInvariant();
    return CryptographicOperations.FixedTimeEquals(Encoding.ASCII.GetBytes(expected), Encoding.ASCII.GetBytes(v1));
}

// ASP.NET: read the body as a string before model binding (Request.EnableBuffering()).
```

A test vector: secret `whsec_test`, timestamp `1765537330`, body
`{"id":"1"}` (10 bytes, no spaces) is signed
`t=1765537330,v1=cd5a8a889c21c99af254d05cb2a801a5cf9b6a71d8e90ee924a92999694f3c9c`.
The Postman collection's "Webhooks" folder computes the signature for any
body.

## Events

| Event | When | `data` |
|---|---|---|
| `order.created` | A new order is the restaurant's to cook: placed, and paid if paid by mobile money (an order for later arrives when it is released to the kitchen) | `order` |
| `order.updated` | Its status or payment changed | `change`, `order` |
| `order.cancelled` | Cancelled - by the customer, the restaurant, your POS, or TastyLife | `order` (with `cancellation`) |
| `courier.assigned` | A driver took the delivery | courier facts |
| `courier.arrived` | The driver is at the restaurant | courier facts |
| `courier.picked_up` | The driver has the food | courier facts |
| `store.status_changed` | The store opened, closed, paused or went busy - from your POS, the restaurant's portal, or its opening hours | store state |
| `menu.import_finished` | Your menu push finished, succeeded or failed. Always sent, whatever events the location chose | `import` (as the status address answers, without the diff, plus `status_url`) |
| `test.ping` | "Send a test" in the portal or the console | `message` |

New event types and new fields may appear without notice: ignore what you do
not know. Read `schema` first.

### `order.created`

```json
{
  "schema": "pos.order.created.v1",
  "id": "a6f0c1d2-7e8f-4a5b-9c0d-1e2f3a4b5c6d",
  "type": "order.created",
  "version": 1,
  "occurred_at": "2026-12-12T11:02:10.512Z",
  "location_id": "4f7c2a9e-1b3d-4c5e-9f60-7a8b9c0d1e2f",
  "environment": "production",
  "data": {
    "order": {
      "id": "0b9c8d7e-6f5a-4b3c-2d1e-0f9a8b7c6d5e",
      "reference": "TL-7K2Q9D",
      "status": "placed",
      "fulfilment": "delivery",
      "placed_at": "2026-12-12T11:02:10+00:00",
      "scheduled_for": null,
      "accepted_at": null,
      "ready_at": null,
      "delivered_at": null,
      "cancelled_at": null,
      "estimated_ready_at": null,
      "pos_order_id": null,
      "customer": {"first_name": "Amani"},
      "items": [
        {
          "id": "5d4c3b2a-...",
          "menu_item_id": "9e8d7c6b-...",
          "plu": "PLU-1001",
          "name": "Classic burger",
          "quantity": 2,
          "unit_price_centimes": 900000,
          "line_total_centimes": 1800000,
          "notes": "No onions",
          "options": [
            {"option_id": "1a2b3c4d-...", "plu": "OPT-CHEESE", "name": "Cheese", "price_delta_centimes": 50000}
          ],
          "components": []
        }
      ],
      "currency": "CDF",
      "totals": {
        "subtotal_centimes": 1800000,
        "delivery_fee_centimes": 200000,
        "small_order_fee_centimes": 0,
        "busy_fee_centimes": 0,
        "tax_centimes": 0,
        "tax_inclusive": true,
        "discount_centimes": 0,
        "adjusted_centimes": 0,
        "total_centimes": 2000000,
        "tip_centimes": 100000
      },
      "payment": {"method": "cash", "status": "cash_on_delivery", "cash_to_collect_centimes": 2100000},
      "delivery": {"area": "Gombe"},
      "cancellation": null
    }
  }
}
```

- `fulfilment`: `delivery` (a TastyLife driver collects it) or `pickup` (the
  customer collects it at the counter; `delivery` is then `null`).
- `items[].plu` and `options[].plu` are your own ids when the menu came from
  your [menu push](#menu-push); `null` for dishes made in the portal.
- `items[].components`: the dishes of a combo.
- `payment.method`: `cash`, or a mobile-money network. `payment.status`:
  `paid`, `cash_on_delivery`, `awaiting_payment`, `refund_required`,
  `refunded`. `cash_to_collect_centimes` is what the driver (or the counter,
  for pickup) collects, tip included.
- `tip_centimes` is the driver's and is not in `total_centimes`.
- About the customer, only the first name is sent; about the address, only the
  area. The driver delivers; the kitchen needs neither.
- Statuses: `placed`, `accepted`, `preparing`, `ready`, `dispatched` (a driver
  is assigned), `picked_up`, `delivered`, `cancelled`.

### `order.updated`

```json
{
  "schema": "pos.order.updated.v1",
  "type": "order.updated",
  "data": {
    "change": {"type": "status", "from": "accepted", "to": "preparing"},
    "order": { "...": "the whole order, as in order.created" }
  }
}
```

`change.type` is `status` or `payment` (for example `{"type": "payment", "from": "pending", "to": "succeeded"}`).

### `order.cancelled`

```json
{
  "schema": "pos.order.cancelled.v1",
  "type": "order.cancelled",
  "data": {
    "order": {
      "id": "0b9c8d7e-...",
      "status": "cancelled",
      "cancelled_at": "2026-12-12T11:09:44+00:00",
      "cancellation": {"code": "customer_cancelled", "message": "You cancelled this order."},
      "...": "the rest of the order"
    }
  }
}
```

Stop preparing it. Cancellation codes: `item_unavailable`, `kitchen_closed`,
`too_busy`, `customer_asked`, `other` (the restaurant or your POS),
`customer_cancelled`, `not_accepted` (nobody accepted it in time), `no_driver`,
`operations`, `delivery_failed`, `payment_not_received`, `schedule_missed`.

### `courier.assigned`, `courier.arrived`, `courier.picked_up`

```json
{
  "schema": "pos.courier.arrived.v1",
  "type": "courier.arrived",
  "data": {
    "order_id": "0b9c8d7e-...",
    "reference": "TL-7K2Q9D",
    "stage": "atRestaurant",
    "courier": {"display_name": "Jean K.", "vehicle_type": "moto"},
    "pickup_eta_at": "2026-12-12T11:20:00+00:00"
  }
}
```

The driver's first name and initial, enough to greet them at the counter; no
phone number and no id.

### `store.status_changed`

```json
{
  "schema": "pos.store.status_changed.v1",
  "type": "store.status_changed",
  "data": {
    "previous": "open",
    "status": "busy",
    "opens_at": null,
    "busy": {"extra_minutes": 20, "until": "2026-12-12T13:00:00+00:00"},
    "paused_until": null
  }
}
```

`status`: `open`, `busy` (taking orders, longer waits), `paused` (no orders
for a while), `closed` (outside opening hours; `opens_at` says when it
reopens), `unavailable` (switched off by TastyLife). Checked about every 30
seconds.

## Endpoints

All paths start with `/pos/locations/{location}`.

| Method and path | What it does |
|---|---|
| `GET /` | The location, its branch and its store state |
| `PATCH /` | Tell TastyLife your own store id: `{"external_location_id": "STORE-12"}` |
| `GET /orders` | Orders, most recently changed first. `status`, `updated_since` (ISO 8601), `limit` (1-100, default 50) |
| `GET /orders/{order}` | One order (the `order` of `order.created`) |
| `POST /orders/{order}/accept` | Accept it. `prep_minutes` (1-240), `pos_order_id` |
| `POST /orders/{order}/reject` | Refuse or cancel it. `reason` (required), `note` |
| `POST /orders/{order}/status` | `status`: `preparing`, `ready` or `picked_up`; `pos_order_id` |
| `POST /orders/{order}/delay` | The kitchen is late: `extra_minutes` (1-120). Moves the ready and arrival times; the customer is told |
| `GET /store` | The store state |
| `PUT /store/status` | `{"status": "closed", "until": "...", "reason": "..."}` or `{"status": "open"}` |
| `PUT /store/busy` | `{"extra_minutes": 20, "minutes": 60}` |
| `DELETE /store/busy` | End busy mode |
| `POST /items/snooze` | `{"plus": ["PLU-1001"], "until": "..."}` |
| `POST /items/unsnooze` | `{"plus": ["PLU-1001"]}` |
| `GET /menu` | The menu as TastyLife holds it now, in the push shape |
| `POST /menu` | Send the whole menu (`?dry_run=true` for the diff only) |
| `GET /menu/imports/{import}` | A menu push's result |
| `POST /sandbox/orders` | Sandbox only: a test order, sent to you as `order.created`. `fulfilment`: `delivery` (default) or `pickup`. 422 on a production location |

### Accept an order

```http
POST /api/v1/pos/locations/{location}/orders/{order}/accept
Idempotency-Key: 7d1c...
{"prep_minutes": 15, "pos_order_id": "R-1001"}
```

`200` with the order: `"status": "accepted"`, `"estimated_ready_at"` (now +
15 minutes), `"pos_order_id": "R-1001"`. `pos_order_id` comes back in every
later event. Accepting an order already accepted (or further) answers `200`
with the order as it is; a cancelled order answers `409
INVALID_STAGE_TRANSITION`.

`prep_minutes` is also what the customer sees: until a driver is found, the
customer app's arrival window ("12:40 - 12:55") and the iPhone lock-screen
card are worked out from it (ready time plus the trip). Send it whenever you
can. Accepting the same order again with new minutes (the kitchen is running
behind: "10 more minutes") counts from now and moves the customer's window.

If the restaurant ticked "The POS accepts orders by itself" in its portal, the
kitchen staff are not asked to accept in the portal: your POS should accept
each order as soon as it arrives.

### Refuse or cancel an order

```http
POST /api/v1/pos/locations/{location}/orders/{order}/reject
{"reason": "item_unavailable", "note": "Out of buns"}
```

`reason` is what the customer is told, translated: `item_unavailable`,
`kitchen_closed`, `too_busy`, `customer_asked`, `other`. `note` is for
TastyLife's staff only. Works until the driver has collected the food; after
that, `409` (the restaurant calls TastyLife support).

### Move an order

```http
POST /api/v1/pos/locations/{location}/orders/{order}/status
{"status": "ready"}
```

The stages in between are taken too: `preparing` on a new order accepts it
first; `ready` on an accepted order goes through `preparing`. A stage the
order has passed already answers `200` unchanged. `picked_up` is for a
**pickup** order collected at the counter (it becomes `delivered`); for a
delivery the driver confirms pickup in the driver app, and `picked_up` answers
`409`.

### Report a delay

```http
POST /api/v1/pos/locations/{location}/orders/{order}/delay
{"extra_minutes": 10}
```

The kitchen is running late. `extra_minutes` (1-120) is added to the current
ready time (or to now, if it has passed). The customer's arrival time in the
app moves with it, and from 5 minutes the customer gets a short notification
("Running a little late"). Only for an order that is accepted or being
prepared; otherwise `409`. The answer is the order, with the new
`estimated_ready_at`.

### Read the menu back

```http
GET /api/v1/pos/locations/{location}/menu
```

The menu as TastyLife holds it now, in the shape of a menu push: map your PLUs,
check what a push changed, or start your first push from it. Every dish is
included, also those the restaurant made in its portal: those have
`external_id` null and a push leaves them alone. `id` is TastyLife's own id.
Prices and availability are this branch's: `available`, `hidden`, and
`sold_out_until` for a snoozed dish.

### Store: busy mode and pause

```http
PUT /api/v1/pos/locations/{location}/store/busy
{"extra_minutes": 20, "minutes": 60}
```

Customers see the longer wait before they order, and drivers are sent later.
`extra_minutes` 5-90, `minutes` 5-720. It ends by itself.

```http
PUT /api/v1/pos/locations/{location}/store/status
{"status": "closed", "until": "2026-12-12T14:00:00+01:00", "reason": "Gas cut"}
```

No new orders until `until`, or until you send `{"status": "open"}` when
`until` is left out. `open` ends a pause; it does not open the store outside
its opening hours. All three answer the store state.

### Snooze dishes

```http
POST /api/v1/pos/locations/{location}/items/snooze
{"plus": ["PLU-1001", "PLU-9999"], "until": "2026-12-12T18:00:00+01:00"}
```

```json
{"data": {"snoozed": ["PLU-1001"], "unsnoozed": [], "until": "2026-12-12T17:00:00+00:00",
          "not_found": ["PLU-9999"], "not_supported": [], "applied": true}}
```

Sold out at this branch until `until`, or until unsnoozed when `until` is
left out. `not_found`: no dish with this PLU on the location's menu.
`not_supported`: the PLU is an option, and options cannot be sold out per
branch yet. When none of the PLUs is known: `422`.

## Menu push

Send the location's **whole** menu every time. TastyLife matches everything
by your ids (`external_id`) and changes only what differs.

```http
POST /api/v1/pos/locations/{location}/menu
Idempotency-Key: 2a9b...
```

```json
{
  "currency": "CDF",
  "categories": [
    {"external_id": "CAT-BURGERS", "name": "Burgers", "position": 0,
     "schedule": [{"weekday": 0, "starts_at": "11:00", "ends_at": "22:00"}]},
    {"external_id": "CAT-DRINKS", "name": "Drinks", "position": 1}
  ],
  "option_groups": [
    {"external_id": "GRP-EXTRAS", "name": "Extras", "min_select": 0, "max_select": 2,
     "options": [
       {"external_id": "OPT-CHEESE", "name": "Cheese", "price_centimes": 50000},
       {"external_id": "OPT-BACON", "name": "Bacon", "price_centimes": 100000, "available": false}
     ]}
  ],
  "items": [
    {"external_id": "PLU-1001", "category_external_id": "CAT-BURGERS", "name": "Classic burger",
     "description": "Beef, cheddar, tomato, house sauce", "price_centimes": 900000,
     "available": true, "image_url": "https://cdn.example-pos.com/img/plu-1001.jpg",
     "option_group_external_ids": ["GRP-EXTRAS"], "position": 0},
    {"external_id": "PLU-2001", "category_external_id": "CAT-DRINKS", "name": "Ginger juice",
     "price_centimes": 250000, "available": false,
     "schedule": [{"weekday": 5, "starts_at": "08:00", "ends_at": "12:00"}]}
  ]
}
```

| Field | |
|---|---|
| `currency` | Optional; if sent, must be the branch's (`CDF` or `USD`) |
| `categories[]` | `external_id` (unique), `name`, `position`, `schedule` |
| `option_groups[]` | `external_id` (unique), `name`, `min_select` (0-50), `max_select` (1-50), `options[]` with `external_id` (unique in the group), `name`, `price_centimes` (added to the dish), `available` |
| `items[]` | `external_id` (unique; your PLU), `category_external_id`, `name`, `description`, `price_centimes`, `available`, `image_url` (https), `option_group_external_ids`, `position`, `schedule` |
| `schedule[]` | Serving times (dayparts), in the branch's local time: `weekday` 0 = Monday ... 6 = Sunday, `starts_at`, `ends_at` (`HH:MM`, same day). Sent: replaces the times. Left out: unchanged. Empty list: served whenever the store is open |

Up to 200 categories, 500 option groups and 2 000 dishes.

**What a push does**

- Categories, dishes, option groups and options are created or updated. An
  option group is copied onto each dish that lists it.
- `available: false` makes a dish sold out **at this branch** until a push
  sends it as available (or you unsnooze it).
- A dish you sent before and leave out now is **hidden at this branch**.
- Option groups and options you made and no longer send are removed from the
  dish. Options sent with `available: false` are left out of the dish (they
  cannot be sold out per branch yet).
- Images are fetched in the background, only when the URL changed (https,
  public addresses only, up to 5 MB, no redirects), and cleaned like an
  upload. A failed image is a warning; the dish keeps its old photo.
- **Restaurant-wide:** in TastyLife a dish's name, description and price are
  shared by all branches of the restaurant. A push from one branch changes
  them for the others (the diff warns). Whether a dish can be ordered is per
  branch.
- Dishes the restaurant made in its portal (with no `external_id`) are never
  touched.

**How it runs.** The menu is checked whole first: anything invalid answers
`422 VALIDATION_FAILED` with every problem in `details`, and nothing changes.
Then the push is queued and the answer is `202`:

```json
{"data": {"id": "c1d2e3f4-...", "status": "queued", "dry_run": false, "summary": null,
          "warnings": [], "errors": null, "created_at": "...", "started_at": null, "finished_at": null, "diff": null,
          "status_url": "https://api.tastylife.cd/api/v1/pos/locations/4f7c.../menu/imports/c1d2e3f4-..."}}
```

You get `menu.import_finished` when it is done; or read `status_url` until
`status` is `succeeded` or `failed` (usually a few seconds):

```json
{
  "data": {
    "id": "c1d2e3f4-...",
    "status": "succeeded",
    "dry_run": true,
    "summary": {"applied": false, "availability.sold_out": 1, "categories.create": 2, "images.fetch": 1,
                "items.create": 2, "option_groups.create": 1, "options.create": 1, "schedules.replace": 2},
    "warnings": [
      "Dish names, descriptions and prices are shared by every branch of the restaurant: this push changes them for all of them.",
      "Options cannot be sold out per branch yet: unavailable options of \"Extras\" were left out of the dish."
    ],
    "errors": null,
    "diff": {
      "categories": {"create": [{"external_id": "CAT-BURGERS", "name": "Burgers"}]},
      "items": {
        "create": [{"external_id": "PLU-1001", "name": "Classic burger", "price_centimes": 900000}],
        "update": [{"external_id": "PLU-1002", "changes": {"price_centimes": {"from": 800000, "to": 850000}}}]
      },
      "availability": {"sold_out": [{"external_id": "PLU-2001"}], "disable": [{"external_id": "PLU-3001"}]},
      "option_groups": {"create": [{"item_external_id": "PLU-1001", "external_id": "GRP-EXTRAS", "name": "Extras"}]},
      "options": {"create": [{"item_external_id": "PLU-1001", "group_external_id": "GRP-EXTRAS", "external_id": "OPT-CHEESE", "name": "Cheese"}]}
    }
  }
}
```

`diff` groups changes by kind (`categories`, `items`, `option_groups`,
`options`, `availability`, `schedules`, `images`) and action (`create`,
`update`, `delete`, `enable`, `sold_out`, `disable`, `replace`, `fetch`).
`?dry_run=true` returns the same diff and changes nothing. A push identical to
the last one has an empty diff. Pushes are limited to 30 an hour per
location.

## When the POS is down

TastyLife never leaves an order unseen because a POS is down. The restaurant's
kitchen portal keeps showing every order and:

- does **not** ring for orders your POS received;
- **rings** for a new order your POS did not receive within 60 seconds, or
  whose sending failed;
- **rings** for an order your POS received but nobody accepted within 3
  minutes;
- shows a red line ("Your POS is not receiving orders") and rings for every
  new order when your address is switched off, keeps failing, or webhooks are
  off on TastyLife's side.

An order the kitchen accepts in the portal reaches you as `order.updated`.

## Errors

| HTTP | `error.code` | Meaning |
|---|---|---|
| 401 | `UNAUTHENTICATED` | No key, a wrong key, a stopped or expired key, or your app is switched off |
| 403 | `FORBIDDEN` | `details.reason`: `not_a_pos_provider` (the key's app lacks `pos:integrate`) or `connection_not_active` (the restaurant has not switched the location on, or switched it off) |
| 404 | `NOT_FOUND` | No such location, order or menu import - or not yours |
| 409 | `INVALID_STAGE_TRANSITION` | The order cannot make that move (`details.from`, `details.to`, `details.hint`) |
| 409 | `IDEMPOTENCY_KEY_REUSED` | The same `Idempotency-Key` with a different request |
| 409 | `REQUEST_IN_PROGRESS` | The first request with this key is still running; retry after `Retry-After` |
| 422 | `VALIDATION_FAILED` | `details` names each field and what is wrong |
| 429 | `RATE_LIMITED` | Too many requests; wait `Retry-After` seconds |
| 5xx | `SERVER_ERROR` | Our fault. Retry with the same `Idempotency-Key`; quote `request_id` to support |

```json
{"error": {"code": "INVALID_STAGE_TRANSITION",
           "message": "The driver confirms pickup in the driver app; a POS can mark only a pickup order as collected.",
           "details": {"from": "ready", "to": "picked_up", "hint": "..."},
           "request_id": "2c1d..."}}
```

## Rate limits

| Limit | |
|---|---|
| 300 requests a minute | per key, counted only once the key is verified |
| 30 refused requests a minute | per network address: an address that keeps sending wrong or stopped keys is answered `429` for a minute |
| 30 menu pushes an hour | per location |

Answers carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`; a `429`
carries `Retry-After`. Use webhooks to learn about changes and the API to act
or to catch up (`GET .../orders?updated_since=...`); do not poll every second.

## Versioning and deprecation

- The version is in the path (`/api/v1`) and in every event's `schema`
  (`pos.order.created.v1`).
- Within v1 we only **add**: new endpoints, new optional request fields, new
  response fields, new event types, new values of open lists (statuses,
  cancellation codes, payment methods). Write your code to ignore what it
  does not know.
- A change that could break you - removing or renaming a field, changing a
  type or a meaning, a new required field - is a **new version** (`/api/v2`,
  `...v2` schemas). Both versions then run side by side for at least **12
  months**.
- A deprecated endpoint answers with a `Deprecation` header (RFC 9745) and a `Sunset`
  header (the date it stops), and is listed in the [changelog](#changelog) and
  [docs/api/changelog.md](../api/changelog.md). We also tell every POS
  provider by email at least 6 months before.

## Go-live checklist

Before TastyLife switches you to production locations:

- [ ] Every webhook's signature is checked with the raw body, in constant
      time, and requests more than 5 minutes old are refused.
- [ ] Your endpoint answers `2xx` within 5 seconds and does the work
      afterwards (a queue).
- [ ] Repeats are ignored by `TastyLife-Event-Id`; an older state arriving
      after a newer one is ignored by `occurred_at`.
- [ ] Unknown event types and fields are ignored, not errors.
- [ ] Every write sends an `Idempotency-Key`, and a timed-out write is retried
      with the same key.
- [ ] Orders are accepted (or refused with a reason) within 3 minutes, with a
      real `prep_minutes`.
- [ ] `order.cancelled` stops preparation and shows clearly on the till.
- [ ] Pickup orders are marked `picked_up` when collected; delivery orders are
      left to the driver.
- [ ] Busy mode and pause from the till work, and `store.status_changed` from
      the portal shows on the till.
- [ ] The menu was pushed as a dry run, the diff read with the restaurant,
      then pushed for real; PLUs are stable between pushes.
- [ ] After being offline, the POS catches up with
      `GET .../orders?updated_since=...`.
- [ ] `429` and `5xx` are retried with growing waits, never in a tight loop.
- [ ] API keys and the signing secret are stored encrypted, never in logs,
      and can be replaced without a release.
- [ ] You tested in the sandbox: a simulated delivery order and a pickup order
      end to end, a refusal, a cancellation, a failing endpoint (the portal
      rang), and "Send again" from the log.
- [ ] Your support contact and status page are known to TastyLife.

## Changelog

| Date | Change |
|---|---|
| 2026-12-18 | `POST /orders/{order}/delay`, `GET /menu`, and the `menu.import_finished` event. |
| 2026-12-18 | `POST /sandbox/orders`: make your own test orders with your sandbox key. The Postman collection runs end to end and has a saved example for every request. |
| 2026-12-12 | v1 published: locations, order events, courier events, store status, accept/refuse/status, busy mode, pause, snooze, menu push with dry run, sandbox. |
