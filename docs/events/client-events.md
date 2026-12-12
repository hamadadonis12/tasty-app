# Events the apps send (product analytics)

Close-out B3. The customer and driver apps send these events to Firebase
Analytics (projects in [docs/ops/firebase.md](../ops/firebase.md)). This page
is the list: an event that is not here is not sent. Tests in both apps
(`test/analytics_test.dart`) fail if the code and this page stop matching.

## When anything is sent

Only when **all** of these hold:

1. **The person said yes** to "Help improve the app" (consent purpose
   `analytics`, close-out A6).
   - Customer: asked once, the first time Home shows; changed in Settings >
     Privacy choices. The answer is kept on the phone, and with the account
     once signed in.
   - Driver: asked once, on the dashboard, when the account has no answer;
     changed in Menu > Privacy choices. At each sign-in the account's answer
     wins; an answer given on the phone first is sent to the account.
2. **It is a store (release) build with Firebase settings.** Debug runs and
   tests send nothing.

Before an answer, up to 50 events wait **in the phone's memory only** (never
saved, never sent). A yes sends them, so the first visit and the driver's
sign-up steps are counted; a no, or closing the app, throws them away.
A no, or turning the switch off later, stops events at once and deletes the
phone's analytics id. If the wording of the question changes (the API raises
its version), nothing is sent until the person answers again.

Firebase's own automatic collection is off in the Android manifest and the
iPhone Info.plist until the app turns it on; the advertising id is never read,
the Android AD_ID permission is removed, and nothing is used for ads.

## No personal data

- Events carry **ids, counts, amounts and short codes only**. Each app has a
  fixed list of parameter names (`Analytics.allowedParameters`); any other
  parameter is dropped before sending. Never a name, phone number, email,
  address, position, licence plate, comment or search text.
- Search sends how long the search was and how many results it found, not
  the words typed.
- Customer: no user id is set. Firebase counts with its own random id for
  the installation.
- Driver: the user id is a code made from the driver's id
  (`CrashReporting.pseudonymousId`: SHA-256 of the id with a fixed prefix,
  first 32 characters). The same code is on crash reports. It lets the team
  see that events belong to the same driver, and find the driver in our own
  database when needed, but it does not show the id, name or phone number.
- Order, restaurant, branch, item, banner, offer and delivery ids are our own
  database ids. They identify a thing, not a person.

Text values are cut to 100 characters (Firebase's limit); yes/no values are
sent as 1/0.

## Customer app

The funnel: `app_open` → `view_restaurant` → `add_to_bag` → `begin_checkout`
→ `place_order` → `payment_success` → `order_delivered` → `rate_order`.

| Event | When | Parameters |
|---|---|---|
| `app_open` | The app starts (not on return from the background). | none |
| `view_restaurant` | A restaurant page opens. | `restaurant_id`, `branch_id` |
| `add_to_bag` | A dish or meal deal goes into the bag (from a dish page, the options sheet, quick add, or a reorder). | `item_id`, `branch_id`, `quantity`, `value` (price × quantity, in francs) |
| `begin_checkout` | The checkout screen opens. | `branch_id`, `items` (units in the bag), `value` (bag subtotal) |
| `checkout_problem` | Checkout could not go on: the price check or placing the order failed, the bag needs reviewing, or the answer was lost. | `reason` (the API error code, e.g. `itemUnavailable`, `network`, `validationFailed`) |
| `place_order` | The server accepted the order. | `order_id`, `branch_id`, `value` (order total), `currency`, `method` (cash or the mobile-money network id), `fulfilment` (delivery or pickup) |
| `payment_success` | A mobile-money payment was confirmed by the provider. | `order_id`, `method` (network name, e.g. M-Pesa) |
| `payment_failed` | A mobile-money payment was declined, or could not be started. | `order_id`, `method`, `reason` (`declined`, or the API error code) |
| `order_delivered` | The tracking screen learns the order was delivered (once per order per app run). | `order_id` |
| `rate_order` | A rating was sent. | `order_id`, `rating` (food, 1-5), `driver_rating` (1-5, when given) |
| `reorder` | "Reorder" put a past order back in the bag. | `order_id`, `items` (units added), `missing` (dishes no longer available) |
| `search` | A search finished (once typing pauses). Filter on `no_results` = 1 for searches that found nothing. | `query_length`, `results`, `no_results` (1/0) |
| `banner_view` | A promoted banner was on screen (once per banner per app run). | `banner_id`, `placement` |
| `banner_tap` | A promoted banner was tapped. | `banner_id`, `placement` |

Cash orders have no payment events: they are paid at the door.
`order_delivered` is what the app saw; the server's order history is the
true count. `source` is reserved for telling where an action came from and is
not sent yet.

## Driver app

The sign-up funnel: `sign_up_start` → `sign_up_code_sent` →
`sign_up_complete` → `documents_uploaded` → `agreement_accepted` →
`payout_added` → `go_online`. The work funnel: `go_online` → `offer_shown`
→ `offer_accepted` → `delivery_completed`.

| Event | When | Parameters |
|---|---|---|
| `app_open` | The app starts. | none |
| `sign_up_start` | The "Apply to drive" form opens. | none |
| `sign_up_code_sent` | The details were accepted and the text-message code sent. | `vehicle` (moto, car, ...) |
| `sign_up_complete` | The code was right: the account exists and the driver is signed in. | none |
| `documents_uploaded` | One identity document was uploaded. | `document` (id_card, licence, photo or insurance) |
| `agreement_accepted` | The driver terms were accepted. | none |
| `payout_added` | A payout account was saved. | none |
| `go_online` | The server put the driver online. | none |
| `go_offline` | The server put the driver offline. | none |
| `offer_shown` | An offer is on screen (once per offer). | `offer_id`, `grouped` (1 for a second order on the same trip) |
| `offer_accepted` | The server gave the driver the delivery. | `offer_id`, `grouped` |
| `offer_declined` | The driver declined and the server recorded it. | `offer_id`, `grouped` |
| `delivery_completed` | The server marked the delivery delivered (code, photo or leave at door). | `delivery_id` |

Offers that run out are not sent: shown minus accepted minus declined is the
number that expired. `value`, `currency` and `reason` are allowed for later
driver events but not sent yet.

## Adding an event

1. Add it to `AnalyticsEvent` in `apps/<app>/lib/services/analytics.dart`
   (lower case with underscores, at most 40 characters, not a name Firebase
   keeps for itself).
2. New parameter? Add it to `Analytics.allowedParameters` only if it is an
   id, count, amount or short code, never anything that names a person.
3. Call `Analytics.instance.track(AnalyticsEvent.x, {...})` with one line where
   it happens.
4. Add a row here. The tests check that steps 1-2 and this page match.
