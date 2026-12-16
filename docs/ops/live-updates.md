# Live updates: order status without refreshing

How an order's status reaches the customer (and the driver) by itself - in
the app, on the iPhone lock screen and Dynamic Island, on the Android lock
screen, and in the home-screen widgets - and what the server needs for each.

## The short version

| Where | App open | App in the background | App closed | Needs on the server |
|---|---|---|---|---|
| Inside the customer app | Live channel (Reverb) + polling | - | - | `REVERB_*` (falls back to polling without it) |
| Inside the driver app | Event feed + live channel wake-up | - | - | the same |
| iPhone Live Activity (lock screen, Dynamic Island) | Updated by the app | APNs, pushed by the server | APNs, pushed by the server | **APNs key on the push service** |
| iPhone home-screen widget | Updated by the app | Woken by the order push | Woken by the order push (not after a swipe-away) | Firebase with the Apple key uploaded |
| Android lock-screen order card | Updated by the app | Redrawn from the order push | Redrawn from the order push | Firebase |
| Android home-screen widget | Updated by the app | Redrawn from the order push | Redrawn from the order push | Firebase |

## 1. Inside the apps

**Customer app.** When signed in, the app reads `GET /events` to learn where
the live socket is, joins its own channels (`private-customer.{id}` and
`private-user.{id}` only) and listens (`lib/services/customer_live_updates.dart`).

- `order.changed` and `delivery.*` events: the active orders are read again,
  and the lock-screen card, the Live Activity and the widgets are redrawn.
- `driver.location` and `chat.message`: only the screen showing that order
  checks again (the map moves) - no full reload.
- `wallet.changed`: the wallet balance is read again.
- Polling is the safety net, not the main road: Home checks every 60 seconds
  while an order is on its way, and the tracking screen polls at the
  server's pace (`poll_after_seconds`), more slowly while the socket is
  connected. If the socket drops, nothing is missed - only slower.
- **Back in the foreground** the socket reconnects, Home reads the orders,
  and (new) the live-update service reads the orders and redraws the card at
  once, so events sent while the app was away are not waited for.

**Driver app.** The durable event feed is the source of truth
(`lib/services/realtime_synchroniser.dart`): it is read on the server's
interval, and a live-socket event only makes it read at once. Coming back to
the foreground refetches everything (`driver_app.dart`). A missed or repeated
event is harmless.

## 2. iPhone Live Activity (lock screen and Dynamic Island) with the app closed

1. When the order card starts, the app asks iOS for the activity's push token
   and sends it to `PUT /customer/orders/{order}/live-activity`
   (`LiveActivityBridge.swift` → `lib/services/live_activity.dart`).
2. Every order status change, every delivery stage change (driver assigned,
   picked up, on the way, arrived) and every kitchen estimate change sends
   the card's new state through the push service to Apple, push type
   `liveactivity`, topic `com.hagobsarkissian.tastylife.push-type.liveactivity`
   (`LiveActivities`, `SendLiveActivityUpdate`, `apps/push-notifications/src/senders/apns.ts`).
3. Delivered or cancelled ends the card (dismissed after 15 minutes) and the
   tokens are forgotten.
4. **New: the minute sweep** (`orders:refresh-live-cards`). Some changes are
   not a status change: the arrival window passing ("Running late"), a new
   estimate, a driver swapped by operations, or an event lost on the way.
   Every minute the server compares what each order's card would show now
   with what it last sent, and sends it again when it differs. It sends
   nothing when nothing changed.

Timed jobs that change a status go through the same order state machine, so
they send the same pushes: unaccepted orders cancelled
(`orders:cancel-unaccepted`), unpaid orders expired (`orders:expire-unpaid`),
scheduled orders released or cancelled (`orders:release-scheduled`), orders
nobody would carry (`dispatch:sweep`), stranded deliveries escalated or
reassigned (`deliveries:escalate`). Anything those change without a
status (a reassigned driver) is caught by the minute sweep.

### What the server needs (Push health shows "Apple: Not set" today)

Live Activity updates go **directly to Apple** - Firebase cannot send them.
On the **push-notifications service** (`deploy/.env`, read by `deploy/compose.yml`):

```
APNS_KEY_PATH=/run/secrets/tastylife/apns.p8     # the .p8 file, mounted into the container
APNS_KEY_ID=XXXXXXXXXX                           # the key's Key ID (10 characters)
APNS_TEAM_ID=XXXXXXXXXX                          # the Apple Developer Team ID
APNS_CUSTOMER_BUNDLE_ID=com.hagobsarkissian.tastylife
APNS_ENVIRONMENT=production                      # "sandbox" only for builds run from Xcode
```

- Use **the same Apple key (.p8), Key ID and Team ID that were uploaded to
  Firebase** (Firebase → Project settings → Cloud Messaging → Apple app
  configuration). One APNs key works for both.
- The topic is made from the bundle id:
  `com.hagobsarkissian.tastylife.push-type.liveactivity`. Change
  `APNS_CUSTOMER_BUNDLE_ID` only together with the app's `CUSTOMER_BUNDLE_ID`
  (`apps/customer/ios/Flutter/AppGroup.xcconfig`).
- Restart the push service. Push health then shows "Apple: Connected"; place
  a test order on an iPhone, lock it, move the order on in the restaurant
  portal - the card changes within seconds.

## 3. iPhone home-screen widget with the app closed

The widget reads what was last written into the App Group
(`OrderWidgetSnapshot`). The app writes it whenever the order moves while it
runs. While the app is closed (new):

- Order pushes to iPhones (`order.changed`) now carry `content-available`,
  so iOS wakes the app for a moment, and `card_state`: the card's whole state
  in the customer's language (`LiveActivities::pushData`).
- When nothing about the status changed but the card did (the minute sweep),
  a silent `order.card` push is sent instead: no sound, nothing shown.
- `OrderPushWidgetUpdater` (in `LiveActivityBridge.swift`, registered in
  `AppDelegate.swift`) writes `card_state` into the App Group, keeping the
  logos and words the app last wrote, and calls
  `WidgetCenter.shared.reloadAllTimelines()`. Delivered or cancelled clears it.

Limits set by Apple: a background wake-up is not guaranteed (Low Power Mode,
many pushes in a short time), and **an app the customer swiped away is never
woken**. The widget then catches up the next time the app runs; the Live
Activity is not affected (Apple delivers it directly).

Needs: Firebase with the Apple key uploaded (already required for every
iPhone notification), and the app's "Remote notifications" background mode
(already in `Info.plist`).

## 4. Android lock-screen order card and widget with the app closed

`OrderPushReceiver` (`android/.../OrderWidget.kt`) receives every order push
from Google Play services, even when the app is closed, and redraws the
ongoing order card and the widget from the push's fields (restaurant,
reference, status, estimate, driver). It now also accepts the silent
`order.card` push, which Firebase sends as a data-only, high-priority
message: the card's window, "Running late" or driver change without a
notification sound. Needs: Firebase.

## 5. Checking it

| Check | How |
|---|---|
| Socket in use | Admin → Push health / API logs; the app's tracking screen polls less often when connected |
| Live Activity pushes | Push health → "Apple" line, and the results list for type `live_activity` |
| The sweep | `php artisan orders:refresh-live-cards` prints how many cards it sent |
| A card left "On time" after its window | Should flip to "Running late" within a minute; if not, check the scheduler is running (`schedule:work` / cron) and Push health |

## Settings summary

- `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST` on the
  API (live channels; without them the apps poll).
- `APNS_KEY_PATH`, `APNS_KEY_ID`, `APNS_TEAM_ID` (and
  `APNS_CUSTOMER_BUNDLE_ID`, `APNS_ENVIRONMENT`) on the push service.
- The Apple .p8 key uploaded in Firebase Cloud Messaging for the iPhone app.
- The Laravel scheduler running every minute (for `orders:refresh-live-cards`
  and the timed jobs).
