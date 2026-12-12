# Live order tracking on the lock screen

Lets the customer follow an order from the lock screen without unlocking the
phone — restaurant, stage headline, ETA window, on-time badge, progress bar,
driver + vehicle + plate, and a **Track order** action that deep-links into
the tracker.

Code: [`apps/customer/lib/services/live_order_notification.dart`](../apps/customer/lib/services/live_order_notification.dart)

## How it is driven (CA-10)

The card follows the real order. `LiveOrderCard`
([`live_order_card.dart`](../apps/customer/lib/services/live_order_card.dart))
turns what the backend said into the card and calls `update()` / `clear()`:

| Moment | Who calls | Behaviour |
| --- | --- | --- |
| App start | `main.dart`: `LiveOrderNotification.init()` | Creates the channel, installs the tap handler |
| First answer about an order | `LiveOrderCard.show()` | Permission asked once (in context: an order is on its way), first card |
| Every tracking check | `TrackingController.refresh()` | Card refreshed silently |
| Order moves (live update, G-20) | `CustomerLiveUpdates` | Order and tracking read again, card refreshed |
| Stage changes | `LiveOrderCard.show()` | Card replaced in place, buzzes once |
| Delivered or cancelled | `LiveOrderCard.show()` / `clear()` | Card removed |
| Signed out | `CustomerLiveUpdates`, `TrackingController` | Card removed |

The headline is the tracking screen's own wording (the delivery's stage label
from the backend, or the order's status). The arrival time is the backend's
estimate, the driver is the first name the backend sends, and "On time" /
"Running late" appear only when there is an estimate (late once the arrival
window has passed, as the server says). Without them the card simply leaves
them out. The progress bar moves in fixed steps by stage, never on a timer.

Since Live Activity v2 the iPhone Live Activity, the Android notification and
both home screen widgets share one layout, HungerStation's in TastyLife's
colours: restaurant and TastyLife logo, the order card's sentence, the
arrival window in large type with "On time" / "Running late", a three-part
bar, and the driver (first name, "model | plate") or, before one, the
restaurant's logo and the order reference, with "Track order". Details:
[ops/ios-live-activity.md](ops/ios-live-activity.md).

The card is refreshed while the app runs (in front, or briefly in the
background on Android). With the app closed, push notifications tell the
customer that the order moved.

## Platform status

**Android.** An ongoing, public notification drawn by the app's own code
in the card's layout (`OrderCardViews.kt`: a compact view in the shade, the
full card when expanded and on the lock screen), because the notifications
plugin cannot draw custom layouts. Where that cannot be shown the plugin's
plain notification (text and a progress bar) is used.

**iPhone — Live Activity.** On iOS 16.1 and later the order is shown as a
Live Activity (lock screen and Dynamic Island) instead of the notification
card, and updated by the server through Apple while the app is closed. The
Swift code is in `apps/customer/ios`; the Xcode target is created once on a
Mac: see [ops/ios-live-activity.md](ops/ios-live-activity.md). On older
iPhones, or with Live Activities switched off, the notification card is
shown as before.

**Android, app closed.** The order push carries the restaurant, reference,
estimate and driver (first name, vehicle model, plate); `OrderPushReceiver.kt`
redraws both the notification and the home screen widget from it, keeping
the logos the app stored, in the app's words. (`customerBackgroundMessage`
no longer draws the card on Android: it would replace it with the plain
one.)

## Home screen widgets

Android (`OrderWidget.kt`) and iPhone (`ios/OrderWidgets`): the current
order, or "No active order" with an Order button, kept up to date by the app
(`lib/services/order_widget.dart`) and, on Android, by order pushes.
