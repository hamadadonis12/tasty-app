# Live order tracking on the lock screen

Lets the customer follow an order from the lock screen without unlocking the
phone — restaurant, stage headline, ETA window, on-time badge, progress bar,
driver + vehicle + plate, and a **Track order** action that deep-links into
the tracker.

Code: [`apps/customer/lib/services/live_order_notification.dart`](../apps/customer/lib/services/live_order_notification.dart)

## What ships today (mock data)

The card is driven by the local order simulation in `CartController`
(`simStage` / `simProgress`), so it is demoable with no backend:

| Moment | Call | Behaviour |
| --- | --- | --- |
| App start | `LiveOrderNotification.init()` | Creates the channel, installs the tap handler |
| Order placed | `requestPermission()` → `_syncLiveNotification(alert: true)` | Permission prompt in context, first card |
| Stage change | `_syncLiveNotification(alert: true)` | Card replaced in place, buzzes once |
| Every 5 s | `_syncLiveNotification()` | Progress bar advances silently |
| Order received | `clear()` | Card removed |

Stages map to headlines as: `placed` → "Order confirmed", `preparing` → "Your
order is being prepared", `outForDelivery` → "Your order is on the way",
`arrived` → "<Driver> has arrived".

## Platform status

**Android — production-shaped already.** An `ongoing`,
`Category.progress` notification with `Visibility.public` renders on the lock
screen exactly as designed, with a live progress bar and the action button.
Swapping the simulation for a real feed is the only change needed.

**iOS — partial.** Today each stage change posts a time-sensitive lock-screen
banner. The rich always-on card in the reference design is a **Live Activity**,
which local notifications cannot produce. It needs:

1. A native **ActivityKit widget extension** target in the Xcode project, with
   an `ActivityAttributes` struct matching the fields in `update()`
   (restaurant, headline, ETA window, driver, vehicle, progress, on-time).
2. `NSSupportsLiveActivities = YES` in `Info.plist`.
3. An **APNs push token per Activity**, forwarded to the backend. iOS will not
   redraw a locked-screen Activity from local code — the update must arrive as
   a push.

## What the backend must provide

Replace the simulation with a push (or websocket) carrying:

```jsonc
{
  "orderId": "TL-48213",
  "stage": "outForDelivery",     // placed | preparing | outForDelivery | arrived
  "progress": 0.62,              // 0..1, drives the progress bar
  "etaFrom": "2026-09-04T02:29:00Z",
  "etaTo":   "2026-09-04T02:44:00Z",
  "onTime": true,                // drives the green/orange badge
  "driver":  { "name": "Ahmed", "vehicle": "Motorbike", "plate": "9821 AB/05" },
  "restaurant": "Zaatar W Zeit"
}
```

Call `LiveOrderNotification.update(...)` with those fields — the signature
already matches, so the wiring is a one-line swap at the call site in
`CartController._syncLiveNotification`.

For iOS Live Activities the same payload goes to APNs on the
`liveactivity` push type, keyed by the per-Activity token from step 3.
