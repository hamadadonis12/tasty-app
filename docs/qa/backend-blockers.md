# Backend blockers

Deliberately **not** addressed in the frontend stabilization passes. Each is a
release blocker that cannot be closed from the client.

## 1. Orders are not synchronized — backend complete, customer app not connected

`ApiService.saveOrderToDatabase` has its HTTP call commented out; it sleeps
400ms and returns `true`. The Laravel project exposes only its default web
route. An order placed in the customer app never reaches the restaurant,
driver or admin surfaces.

**Status: the backend half exists.** There is an order state machine with
append-only history, idempotency keys on every important write, one shared
event stream, and an end-to-end HTTP test that takes a seeded order from
dispatch through acceptance, the pickup stages, handover verification,
completion and a single earnings row, checking the owner and admin views at
each step.

A defect this surfaced is worth recording: completing a delivery did not move
the order, so the delivery reached Delivered while the restaurant's board still
read Ready. Assignment, pickup and completion now carry the order with them.

**Still open:** the Customer app is frozen and does not call any of it.
`ApiService.saveOrderToDatabase` still sleeps and returns true. Connecting it
is a separate, agreed piece of work.

## 2. OTP is not verification — still open

`login_verification_screen.dart` signs the user in when
`_otpCtrl.text.length == 6`. Any six digits work and nothing is sent.

Needed: real OTP lifecycle, delivery, expiry, rate limits and server-side
sessions.

## 3. Payments are labels — still open, and out of scope

Orange Money, Airtel Money, card and cash are selectable labels. Checkout
authorizes nothing and confirms nothing.

Needed: payment provider flows, webhooks, and reconciliation against the
charged currency.

Explicitly **not** addressed by the driver/backend/portals work, and not
scheduled. Nothing in the system claims a payment was taken.

## 4. Delivery PIN — backend complete, not yet closed

**Status: domain and endpoint implementation complete. Closes fully once the
Driver app is connected and the full flow runs on a device.**

The backend no longer has the weakness this blocker describes. Codes are
generated server-side, stored only as an Argon2id hash, verified by the
server, limited to five attempts and then locked, and every attempt is
recorded with its outcome. The submitted value is never stored and never
logged - a near-miss is still most of a four-digit secret.

Proven by test, not by inspection:

- no driver-reachable response contains the code or its hash, asserted by
  sweeping whole response bodies rather than checking named fields
- a failed verification does not echo the submitted code back
- neither the code nor an attempt reaches the log
- a locked delivery refuses even the *correct* code
- completion is idempotent: five retries produce exactly one earnings row
- an administrator cannot see the code either; the demo endpoint re-issues
  rather than reveals, because there is no way back from the hash

**Closed.** The Driver app has been rewritten. `_demoHandoverCode` is gone, and
guard tests scan every source file for a literal code comparison, for anything
holding an "expected" code, and for any call to the administrator endpoint that
re-issues one - so it cannot come back quietly.

The flow has been run on the iOS Simulator against the live API: the
administrator retrieved the code outside the Driver API, a wrong code was
refused and counted, the correct one completed the delivery, and five repeats
paid once. The app submits what the driver typed and renders the answer; it
never learns the value it is checking against.

**Still open behind it:** the demo affordance that re-issues a code exists only
in local and testing and answers only for seeded demo orders. A production
deployment has no such route at all. That is the intended end state, not a gap.

## 5. Dispatch — backend complete, not yet operationally closed

**Status: domain, endpoints and realtime complete. Closes operationally once
the Driver app is connected and the walkthrough runs on a device.**

Assignment is decided entirely by the backend. H3 resolution 8, ring expansion
from the pickup branch, nine eligibility filters each proven to exclude on its
own, deterministic ranking, and atomic acceptance enforced by partial unique
indexes rather than by application logic.

Simultaneous acceptance is proven twice: at the database, with two connections
in overlapping transactions asserting the loser was genuinely blocked before
being refused, and over HTTP with two tokens through curl_multi producing one
200 and one `OFFER_TAKEN_BY_ANOTHER_DRIVER`.

There is no endpoint by which a driver creates or assigns an offer, and a test
asserts the absence.

**Closed operationally.** The Driver app is connected and receives offers the
backend created. `_triggerSimulatedOffer` is gone, and a guard test fails on
anything shaped like local offer generation or self-assignment - including on
the repository interface, so the capability cannot exist for an implementation
to offer.

Running it surfaced one real gap that the tests had not: lapsed offers were
never closed, and because dispatch will not re-offer to a driver already
holding an open offer, an order whose offer merely timed out stopped being
dispatched to anyone. OfferSweeper now expires them and re-dispatches, on a
one-minute schedule.

v1 architecture note, unchanged: Tasty drivers only, managed by the Tasty
admin portal. Restaurant owners see the assigned driver's display name,
vehicle, ETA and stage for their own orders - nothing more, and there is no
endpoint through which they could see more.

## 6. KYC — manual workflow complete, identity verification is not

**Status: the manual review workflow is complete. Identity verification
remains a production limitation and is not closed by this work.**

KYC status comes from the backend. An administrator reviews uploaded documents
and approves, rejects or suspends; rejection and suspension require a recorded
reason; every decision writes an append-only event and an audit row; and losing
approval takes the driver offline in the same transaction rather than leaving
them in the pool wondering why no offers arrive.

Identity documents sit behind `admin.driver.kyc.review`, which is separate from
`admin.driver.view` - seeing who is on shift is not a reason to open someone's
papers.

**Not closed, and not closable by this work.** Nothing here verifies a document
against an issuing authority. A convincing forgery passes, because the check is
a person looking at an image. "KYC approved" in this system means "an
administrator looked at it", which reads as a much stronger claim than it is.
Real verification needs an identity provider integration, and until there is
one this is a production limitation rather than a completed feature.


---

## Where this stands

| Blocker | State |
|---|---|
| 1 — orders not synchronized | Backend and Driver done. **Customer app not connected** — it is frozen and still returns true without calling anything. |
| 2 — OTP is not verification | **Open.** Not addressed. |
| 3 — payments are labels | **Open, and out of scope.** Nothing claims a payment was taken. |
| 4 — delivery PIN insecure | **Closed.** Server-side, hashed, attempt-limited, audited, run on a device. |
| 5 — dispatch hard-coded | **Closed operationally.** H3 dispatch, atomic offers, Driver app connected. |
| 6 — KYC hard-coded | **Workflow closed. Identity verification remains a production limitation.** |

What has *not* been done on a device: keyboard behaviour, the system back
gesture, and anything needing a real tap. The simulator cannot be driven by tap
(`simctl` has no tap command), so the delivery sequence was driven by changing
the backend and letting the app follow. Those need a person with the app in
their hand.

Android has never been built. There is no Android SDK on this machine.

Recorded 2026-09-29, against `driver-backend-portals-demo`, after the Driver
phase.
