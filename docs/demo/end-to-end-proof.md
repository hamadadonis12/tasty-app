# The demo, end to end

One order — **TL-W7IWTZ** — from a tap on a phone to a paid delivery, with
every participant acting through its own interface.

Recorded 2026-10-03 16:59 UTC by `scripts/demo/end-to-end.sh`. This file is generated;
re-running the script overwrites it.

## What "end to end" means here

Each step below says how it was performed, because that is the whole value of
the document. A chain where the kitchen was a curl command proves very little.
This one is:

| How | Steps | What it means |
| --- | --- | --- |
| **tapped** | 6 | Tapped on an iOS Simulator, in the shipped Customer app, by its integration test. |
| **clicked** | 14 | Clicked in Chrome, on the shipped portal's own page. |
| **app code** | 8 | The shipped app's own code against the real API. Real app code and real HTTP, but no device and no screen. |
| **backend** | 4 | An API call made by the harness, because no shipped client performs this. Setup and verification only. |

The Customer app's own integration tests drive a kitchen, a dispatcher and a
driver through raw API calls, which they label BACKEND CONTROL. In this run
those three are the Owner portal, the Admin console and the Driver app
instead — which is the point of running it this way.

The steps marked **backend** are not part of the journey. They are the
harness asking the API whether the click it just made actually changed
anything, and a run where one of those disagreed would fail rather than
appear here.

## The chain

### 1. Customer — Opened the app as a guest - no account, straight to Home

*tapped*

```
integration_test/customer_journey_test.dart step 1, on a simulator
```

### 2. Customer — Chose a delivery location, and saw only restaurants that deliver there

*tapped*

```
step 2 and 3: serviceability comes from the backend's H3 coverage
```

### 3. Customer — Opened a backend menu and customised an item through its modifier groups

*tapped*

```
step 4: the menu, the groups and the prices are all the API's
```

### 4. Customer — Went to checkout, was asked to sign in, and the cart survived it

*tapped*

```
steps 5 to 7: the gate is the only thing that interrupts the journey
```

### 5. Customer — The server validated the cart, then placed exactly one order

*tapped*

```
steps 8 and 9: TL-W7IWTZ exists once, with an idempotency key
```

### 6. Customer — Watched tracking show the backend's own stage, with nothing invented

*tapped*

```
steps 10 and 11: no fabricated ETA, no invented driver
```

### 7. Backend — The order the taps produced is real: TL-W7IWTZ

*backend*

```
{"reference":"TL-W7IWTZ","status":"placed","total_centimes":3525000,"items":1}
```

### 8. Driver — Came on shift: signed in, went online and reported a position

*app code*

```
A driver with a stale position is skipped by dispatch, so this has to happen before the order goes out
```

### 9. Owner — Signed in to the restaurant portal through its own form

*clicked*

```
TastyLife · Burger Lab · Branch · Burger Lab · Gombe · Burger Lab · Limete · All branches (read-only) · Sign out · Dashboard
```

### 10. Owner — Found TL-W7IWTZ - the order just placed on the phone - in the branch queue

*clicked*

```
TL-W7IWTZ
```

### 11. Owner — Opened TL-W7IWTZ and read what the customer actually ordered

*clicked*

```
Items · 1× · Cheese Burger EK · Medium · 33 750 FC · Subtotal · 33 750 FC · Delivery
```

### 12. Owner — Clicked "Accept order" on TL-W7IWTZ

*clicked*

```
The API now reports status "accepted"
```

### 13. Owner — Clicked "Start preparing" on TL-W7IWTZ

*clicked*

```
The API now reports status "preparing"
```

### 14. Owner — Clicked "Mark ready for pickup" on TL-W7IWTZ

*clicked*

```
The API now reports status "ready"
```

### 15. Backend — TL-W7IWTZ is ready for pickup, written by three real clicks

*backend*

```
{"reference":"TL-W7IWTZ","status":"ready","total_centimes":3525000}
```

### 16. Admin — Signed in to the admin console; the overview counts the live order

*clicked*

```
Overview · Every figure comes from the API. · LIVE ORDERS · 3 · DELIVERED TODAY · 1 · CANCELLED TODAY · 0 · DRIVER PAYOUTS TODAY · 1 500 FC
```

### 17. Admin — Saw TL-W7IWTZ waiting for a driver - dispatch does not start on its own

*clicked*

```
TL-W7IWTZ Burger Lab
```

### 18. Admin — Clicked Dispatch, which ran the real H3 ring search

*clicked*

```
TL-DEMO02 Order collected Burger Lab
```

### 19. Backend — Dispatch offered TL-W7IWTZ to 1 driver(s), ranked

*backend*

```
Patrick Mulumba rank 1 score -0.2341 (offered)
```

### 20. Driver — Signed in as a driver and went online, reporting a position

*app code*

```
A driver with no fresh position is correctly invisible to dispatch
```

### 21. Driver — Received the offer dispatch had just created

*app code*

```
Ranked by the H3 ring search, with the server's own expiry
```

### 22. Driver — Accepted it - and a retry with the same key replayed rather than doubling it

*app code*

```
One delivery, whatever the network did
```

### 23. Driver — Walked every stage: to the restaurant, arrived, collected, to the customer, arrived

*app code*

```
Each transition is the backend's; the app holds no copy of the state machine
```

### 24. Driver — The customer's address appeared only after the order was collected

*app code*

```
Withheld by the API until pickup, checked before and after
```

### 25. Driver — Completed the handover with the code the customer held

*app code*

```
The driver's device is never told the code; it submits and the server decides
```

### 26. Driver — Was paid exactly once, and became free for the next delivery

*app code*

```
A second handover attempt does not pay twice
```

### 27. Backend — TL-W7IWTZ is delivered, and the driver was paid for it

*backend*

```
{"reference":"TL-W7IWTZ","stage":"delivered","driver":"Patrick Mulumba","payout_centimes":150000,"delivered_at":"2026-10-03T17:00:06+00:00"}
```

### 28. Owner — Opened the branch report, which now counts the delivery and its revenue

*clicked*

```
PLACED · 4 · DELIVERED · 2 · CANCELLED · 0 · REVENUE · 49 250 FC
```

### 29. Admin — The console overview reflects the finished delivery and the driver's payout

*clicked*

```
Overview · Every figure comes from the API. · LIVE ORDERS · 2 · DELIVERED TODAY · 2 · CANCELLED TODAY · 0 · DRIVER PAYOUTS TODAY · 3 000 FC
```

### 30. Admin — Filtered deliveries to Delivered and found TL-W7IWTZ

*clicked*

```
TL-W7IWTZ Delivered Burger Lab
```

### 31. Admin — Read the audit trail: the chain, under the names that did each part

*clicked*

```
WHEN	ACTION	WHO	ON	REASON	FROM · 03 Oct 20:00	auth.login	Aline Tshibangu · tastylife_admin · User	—	127.0.0.1 · 03 Oct 20:00	auth.login	Didier Kabasele · restaurant_owner · User	—	127.0.0.1 · 03 Oct 20:00	auth.login	Aline Tshibangu · tastylife_admin · User	—	127.0.0.1 · 03 Oct 20:00	auth.logout	Patrick Mulumba · driver · User	—	127.0.0.1 · 03 Oct 20:00	auth.login	Patrick Mulumba
```

### 32. Owner (Shawar'Mama) — A second owner signs in to the same portal and cannot see Burger Lab at all

*clicked*

```
Branch · Shawar'Mama · Bandal · Sign out · Dashboard · Orders · Menu
```

## What this run does not show

- **Payment.** Nothing here charges anybody. There is no payment provider in
  this build and the totals are arithmetic, not money.
- **Road routing.** Distances and ETAs come from H3 hexagon distance with a
  detour factor. They are a placeholder, and wrong wherever the traffic is.
- **Push notifications.** The apps poll a durable event feed. A real
  deployment would need APNs and FCM.
- **Background location.** The Driver app reports its position while it is in
  the foreground. Neither platform keeps that running once the app is
  suspended, and this build declares no background-location entitlement.
- **The Driver app's screens.** The driver steps above are the app's own code
  against the real API, not taps on a device. The taps are covered by the
  Driver app's widget tests, which run against a fake backend.

