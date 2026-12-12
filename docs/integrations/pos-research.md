# How Deliverect connects restaurants' tills: notes for TastyLife's POS API

Research for the TastyLife POS integration ([pos-api.md](pos-api.md)), from
Deliverect's public developer documentation, read in December 2026. It says
what Deliverect does, where TastyLife does the same, and where it does not and
why.

Deliverect sits between ordering channels (Uber Eats, a restaurant's own app)
and restaurants' tills (POS). TastyLife is a channel that also wants to talk to
tills directly. A till company - or Deliverect itself - should be able to read
our documentation and connect without a meeting.

## 1. The two sides: channel API and POS API

Deliverect has a **channel API** (for ordering platforms) and a **POS API**
(for tills). The channel flow, as Deliverect draws it
([Channel Flow](https://developers.deliverect.com/page/channel-flow)):

1. **Registration.** Deliverect calls the channel's `POST /register` with the
   channel and location ids; the channel answers with its callback addresses
   (`statusUpdateURL`, `menuUpdateURL`, `snoozeUnsnoozeURL`, `busyModeURL`,
   and optionally `updatePrepTimeURL`, `courierUpdateURL`). The same call with
   `status=active` / `inactive` starts and stops orders.
2. **Menu push.** Deliverect sends the menu and availabilities to
   `menuUpdateURL`; the channel answers 200 at once and reports the result
   later, asynchronously.
3. **Order creation.** The channel posts the order; Deliverect injects it into
   the POS.
4. **Order status updates.** The POS reports accepted, preparing, ready...;
   Deliverect forwards each to the channel's `statusUpdateURL`.
5. **Cancellation.** The channel sends the same order again with status 100;
   the POS confirms with 110.
6. **Operational webhooks** throughout: snooze/unsnooze, busy mode,
   preparation time, courier status.

Deliverect's own channel webhooks list the same seven: register, menu sync,
snooze/unsnooze, busy mode, courier status, order status, preparation time
([webhooks](https://developers.deliverect.com/reference/webhooks-2)).

On the POS side, Deliverect calls the till for **Register POS**, **Order
Notification**, **Sync Products** (the till then calls Deliverect's
insert-products endpoint), and tables and floors for dine-in
([POS webhooks](https://developers.deliverect.com/reference/pos_webhooks)).

**For TastyLife:** we are both sides at once. Toward the till we play
Deliverect's role (we send orders, the till answers). So our API is shaped
like Deliverect's POS side: **we push events to the till's webhook, and the
till calls our API** to accept, refuse, update, snooze, pause and send its
menu. A till company that already integrates Deliverect will recognise every
step.

## 2. Order statuses

Deliverect numbers its statuses
([Order Statuses](https://developers.deliverect.com/page/order-status)):

| Code | Meaning | Set by |
|---|---|---|
| 10 New | the till received it | POS |
| 20 Accepted | | POS |
| 40 Printed | | POS |
| 50 Preparing | | POS |
| 60 Prepared, 70 Pickup ready | | POS |
| 80-89 | courier assigned, en route, arrived at pickup, en route to drop-off | delivery partner |
| 90 Finalized | no more updates | POS |
| 100 Cancel | the channel asks to cancel | channel |
| 110 Canceled | voided on the till | POS |
| 120 Failed, 121 POS failed, 122 retry failed | the order did not reach the till | system |

The POS cancels by sending status 110 with a reason, and only while the order
is not auto-accepted; a channel cancellation is the same order resent with
status 100, to which the till answers 110
([POS order cancellations](https://developers.deliverect.com/page/pos-order-cancellations)).

**For TastyLife:** we keep our own named statuses (`placed`, `accepted`,
`preparing`, `ready`, `dispatched`, `picked_up`, `delivered`, `cancelled`)
because they are already the vocabulary of our apps, events and reports.
The mapping is one to one: 20 = `accept`, 50 = `status: preparing`, 70 =
`status: ready`, 110 = `reject` (with a reason from our fixed list).
Deliverect's 121/122 ("the POS did not receive the order") is what our kitchen
portal fallback catches: such an order rings in the portal.

## 3. Menu push

Deliverect's insert/update products call takes the location's whole product
list with its categories; a product left out is deleted; a duplicated PLU is
created once; `previewSync=true` reports what would be created, updated and
deleted without doing it; it can answer 200 or 202 (asynchronous)
([Insert/update products](https://developers.deliverect.com/v1.1-restaurants/reference/insert-update-products-and-categories)).
Products are matched by their **PLU**.

**For TastyLife:** the same model - a full menu each time, matched by the
till's own id (`external_id`, its PLU), a **dry run** returning the diff, and
an asynchronous import with a status endpoint. Two differences, both because
of how TastyLife's menu is built:

- a dish's text and price are restaurant-wide in TastyLife, while whether it
  can be ordered is per branch. So a dish missing from a branch's push is
  **hidden at that branch**, not deleted (another branch may sell it), and the
  diff warns that prices change for every branch;
- dishes a restaurant made by hand in the portal (no external id) are never
  touched by a push.

## 4. Snooze (sold out until a time)

Deliverect snoozes products by PLU with a start and an end
(`operations: [{action: "snooze", data: {items: [{plu, snoozeStart, snoozeEnd}]}}]`)
and unsnoozes them the same way
([Snooze / Unsnooze](https://developers.deliverect.com/reference/channel_snooze)).
Menus also carry `snoozed` and a `snoozedProducts` list with `snoozeStart`
and `snoozeEnd`
([Product Availability](https://developers.deliverect.com/page/product-availability)).

**For TastyLife:** `POST .../items/snooze {plus, until}` and
`POST .../items/unsnooze {plus}`. A dish snoozed with no end stays sold out
until unsnoozed. Options (modifiers) cannot yet be sold out per branch in
TastyLife; their PLUs are answered in `not_supported` instead of being
silently ignored.

## 5. Busy mode and store status

Deliverect's busy-mode webhook has three states
([busy mode](https://developers.deliverect.com/reference/channel_busy_mode)):
`PAUSED` (no orders for a while), `ONLINE` (normal), and `BUSY` with an
optional `delay` in minutes added to new orders' pickup time. The answer
echoes the store's status.

**For TastyLife:** the same three ideas, already in the product:
`PUT .../store/status {status: "closed", until}` is PAUSED (a temporary
closure), `{status: "open"}` is ONLINE, and `PUT .../store/busy
{extra_minutes, minutes}` is BUSY with its delay. We also tell the till when
the store changes for any reason - the restaurant pressed a button in the
portal, or the opening hours started or ended - with `store.status_changed`.
Deliverect has no outgoing store-status event to the POS; tills asked for it
in our case because the restaurant may pause from either side.

## 6. Signing, retries and repeats

Deliverect signs its calls with an HMAC-SHA256 of the raw body, hex, in the
`x-server-authorization-hmac-sha256` header; in staging the key is the
channel link or location id, in production a secret from the integration
settings. No timestamp is signed, so a captured call could be replayed.
Deliverect's pages do not state a retry policy, and order status calls can
arrive more than once, so receivers should remember what they applied
([Hookdeck's guide to Deliverect webhooks](https://hookdeck.com/webhooks/platforms/guide-to-deliverect-webhooks-features-and-best-practices),
summarising Deliverect's documentation).

**For TastyLife** (the partner webhooks we already run, tracker G-126):

- HMAC-SHA256 over `timestamp + "." + raw body`, in
  `TastyLife-Signature: t=...,v1=...`: the timestamp is signed, so an old
  request cannot be replayed (refuse anything older than 5 minutes);
- a secret per connection, shown once, rotatable;
- a stated retry policy: 10 tries over about 4 hours, waiting longer each
  time, then "dead" and visible in the log, with "send again";
- an event id on every request (`TastyLife-Event-Id`) to ignore repeats;
- events of one order sent **in order**: a later event waits while an earlier
  one is retried;
- an `Idempotency-Key` header on the till's own calls, so a till retrying an
  "accept" after a timeout gets the first answer.

## 7. What we took, what we left

| Deliverect | TastyLife POS API v1 |
|---|---|
| Register POS / channel callback URLs | An administrator creates the connection, the restaurant switches it on and enters the till's single webhook address in its portal. One address, the event type in the body. |
| Order notification | `order.created` with the full order |
| Order status update (POS → Deliverect) | `accept`, `reject`, `status` calls |
| Status 100 / 110 cancellation | `order.cancelled` event; `reject` call |
| Courier status | `courier.assigned`, `courier.arrived`, `courier.picked_up` |
| Insert products + previewSync | `POST .../menu` (+ `dry_run=true`), async, status endpoint |
| Snooze / unsnooze by PLU | `items/snooze`, `items/unsnooze` |
| Busy mode PAUSED / ONLINE / BUSY | `store/status`, `store/busy`, and `store.status_changed` to the till |
| Preparation time update | `prep_minutes` on accept, returned as `estimated_ready_at` |
| Staging environment | Sandbox locations on the same server: made-up orders, menu pushes as dry runs, nothing real changes |
| Tables and floors (dine-in) | Not needed: TastyLife does delivery and pickup only |

## Sources

- [Channel Flow](https://developers.deliverect.com/page/channel-flow)
- [Channel webhooks list](https://developers.deliverect.com/reference/webhooks-2)
- [POS webhooks](https://developers.deliverect.com/reference/pos_webhooks)
- [Order Statuses](https://developers.deliverect.com/page/order-status)
- [POS - Order Cancellations](https://developers.deliverect.com/page/pos-order-cancellations)
- [Insert/update products (POS)](https://developers.deliverect.com/v1.1-restaurants/reference/insert-update-products-and-categories)
- [Snooze / Unsnooze Products](https://developers.deliverect.com/reference/channel_snooze)
- [Product Availability](https://developers.deliverect.com/page/product-availability)
- [Busy mode webhook](https://developers.deliverect.com/reference/channel_busy_mode)
- [Guide to Deliverect Webhooks (Hookdeck)](https://hookdeck.com/webhooks/platforms/guide-to-deliverect-webhooks-features-and-best-practices) - signing details, as summarised by a third party
