# TastyLife message formats

Every message TastyLife puts on Kafka is described here by a JSON Schema
(draft 2020-12). These files are the contract between whoever writes a
message and whoever reads it (audit G-88). Both sides test against them
(audit G-95):

- the API checks every domain event and push notification it writes
  (`apps/api/tests/Feature/Events/OutboxTest.php`, `MessageContractTest.php`);
- the Push Notification Service checks that its parser accepts what the
  schema allows and refuses what it forbids, and that the results it writes
  follow theirs (`apps/push-notifications/test/schema-contract.test.ts`).

A change to a message on one side without changing its schema, and so the
other side, fails CI.

## Domain events

Written by the API to the `outbox_messages` table in the same database
transaction as the change, then published by `php artisan outbox:relay`
(audits G-87, G-181). Without `KAFKA_BROKERS` none are written.

| Topic | Event | Schema | When |
|---|---|---|---|
| `tastylife.orders` | `order.placed` | `order.placed.v1.schema.json` | A customer placed an order (for now, or for later with `scheduled_for`, G-124) |
| `tastylife.orders` | `order.status_changed` | `order.status_changed.v1.schema.json` | Placed (an order for later released), accepted, preparing, ready, dispatched, picked up, delivered or cancelled |
| `tastylife.deliveries` | `delivery.created` | `delivery.created.v1.schema.json` | A delivery was opened (first dispatch or a reassignment) |
| `tastylife.deliveries` | `delivery.assigned` | `delivery.assigned.v1.schema.json` | A driver accepted the offer |
| `tastylife.deliveries` | `delivery.stage_changed` | `delivery.stage_changed.v1.schema.json` | Every stage, including cancelled and reassigned |
| `tastylife.drivers` | `driver.kyc_status_changed` | `driver.kyc_status_changed.v1.schema.json` | A driver approved, rejected or suspended |
| `tastylife.payments` | `payment.status_changed` | `payment.status_changed.v1.schema.json` | A payment started or changed status |

Every event shares the envelope in `envelope.v1.schema.json`:

```json
{
  "schema": "order.status_changed.v1",
  "envelope": 1,
  "id": "a6f0…",
  "type": "order.status_changed",
  "version": 1,
  "occurred_at": "2026-12-03T10:15:02.120Z",
  "aggregate": { "type": "order", "id": "0b9c…" },
  "request_id": "5d1e…",
  "data": { "order_id": "0b9c…", "from": "ready", "to": "dispatched", "…": "…" }
}
```

- `schema` names the file that describes the message, without
  `.schema.json`. Read it first and ignore schemas you do not know.
- Ids are public ids (UUIDs), never database ids. Events carry no names,
  phone numbers or addresses.
- **Key and order.** The Kafka key is the order id for order, delivery and
  payment events, and the driver id for driver events. Events with the same
  key are published in the order they happened; nothing about one order can
  overtake an earlier event about it.
- **At least once.** An event may arrive twice (after a relay restart, or a
  retry whose first try did reach Kafka). Use `id` to ignore repeats.
- **Gaps.** An event Kafka refuses again and again is set aside after 12
  tries (`php artisan outbox:status` reports it, `outbox:retry` sends it
  again; see docs/ops/runbooks.md), and later events for the same order go on
  without it. A consumer that needs a complete history reads the API.

## Partner webhooks

The order, delivery and payment events are also sent to partner systems
that asked for them (tracker G-126): a second reader of the outbox
(`OutboxTap`, column `outbox_messages.webhooks_at`) writes one delivery per
subscribed endpoint, limited to the partner's restaurants, and
`php artisan partners:webhooks` sends them signed. With
`PARTNER_WEBHOOKS_ENABLED` the outbox is written even without Kafka.

Partners do not get these messages as they are: they get a partner view
(`PartnerScopes::partnerView`), without the request id and without anything
that identifies a person, under its own schema names (`partner.<type>.v1`)
described in [docs/api/partner-events](../api/partner-events). A field added
here is not sent to partners until it is added there too. The partners'
documentation is [docs/api/partner.md](../api/partner.md).

## Push notifications

The wire format between the API and `apps/push-notifications`.

| Topic | Writer → reader | Schema | Key |
|---|---|---|---|
| `push.notifications` | API (`SendPushNotification`, `SendLiveActivityUpdate`, `SendCallPush`) → service | `push.notification.v1.schema.json` | `user:<id>` |
| `push.results` | service → API (`php artisan push:results`) | `push.result.v1.schema.json` | device id |
| `push.results` (`"kind": "status"`) | service → API, at start, every minute and at stop: running or not, which providers have keys (admin Push health page) | `push.status.v1.schema.json` | `status:<instance>` |
| `push.notifications.dead` | service | the unreadable message as received | as received |

These use `"schema": 1` (a number), the format they shipped with.
`examples/` holds a valid message of each; both sides test with them.

## Headers

Every message the API writes carries Kafka headers, which are not part of
the body the schemas describe (audit G-73):

| Header | Meaning |
|---|---|
| `x-request-id` | The API request that caused the message; it is in that request's log lines and Sentry reports |
| `traceparent` | W3C trace context, `00-<trace id>-<span id>-<flags>` |
| `event-type` | Domain events only: the `type`, so a consumer can filter without parsing |

The Push Notification Service logs `x-request-id` with everything it does
for that message and copies both tracing headers onto the results it writes.

## Changing a format

- **Adding an optional field** to `data` is a compatible change: add it to
  the schema (in the same commit as the code) and keep the version.
- **Anything else** - removing or renaming a field, changing its type,
  making it required, narrowing an enum - is a new version: add
  `<type>.v2.schema.json`, write both versions while consumers move over,
  then stop writing v1. Never edit a published version incompatibly.
- Schemas use only the keywords the API's checker supports
  (`apps/api/tests/Support/JsonSchema.php`); it refuses any other, so a
  schema cannot look enforced while it is not.
