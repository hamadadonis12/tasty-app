# Driver app: map-first layout

The driver app's main screens are built around a map, the way leading
delivery-driver apps are: the map fills the screen, a few large controls float
on top of it, and a sheet at the bottom holds the details and the one thing to
do next. Nothing about what the app does has changed: the same server calls,
the same session state, the same rules (the server decides every stage, the
customer's address only appears once the order is collected, only the
customer's code completes a delivery).

## The map: Google street map, or "Map unavailable"

`DriverMap` (`lib/ui/driver_map.dart`) is the one map every screen uses. It
takes a list of markers (driver, restaurant, customer), the leg being driven,
and the parts of the screen covered by the top bar and the sheet, and shows:

- **Google street map** (`lib/ui/street_map.dart`, `google_maps_flutter` at
  the customer app's version) when the build has a Maps key. The view moves to
  keep every marker in the uncovered part of the map.
- **A "Map unavailable" card** on a soft orange background when it has none,
  and in every test. It used to be a drawn grid "map", which drivers took for
  a broken screen. Everything the map shows is also in the sheet, and
  **Navigate** still hands the road route to Google Maps or Waze.

On the street map the line for the leg is straight from the driver to the
stop: a road route needs a routing service the app does not call.

### How the app knows there is a key

At launch the app asks the native side (method channel `tastylife/maps`,
answered in `MainActivity.kt` and `AppDelegate.swift`, read by
`lib/services/maps_key.dart`) whether the build carries a key that is set and
not empty. So the key in the native configuration below is enough; there is
no second switch to forget.

### Where the driver is

On first launch, before the phone's own prompt, the app explains why it
needs the location (`lib/features/onboarding/location_permission_screen.dart`).
Once it is allowed, the home map finds the driver while offline too and
follows them while the app is on screen. Off shift, that position stays on
the phone: nothing is sent to the server until the driver goes online, and
the offline stream stops when the app is put away.

### Figures that appear when the server sends them

The home sheet and the menu show the driver's own figures. Each shows when
the server sends it and is left out otherwise, never made up. Since
enterprise gaps B2 the server sends all of them:

- `rating` on `GET /driver/profile`: `{"average": 4.8, "count": 120}`, from
  the drivers table's `rating_count` and `rating_total`.
- `photo_url` on `GET /driver/profile`: a signed `https://` link, good for
  an hour, to the "photo of you" from the driver's documents once an
  administrator approved it (a small re-encoded copy, without camera or GPS
  details). The initials stand in for it until then.
- `online_seconds` on `GET /driver/earnings`, for the period asked: the
  server records when the driver goes online and offline
  (`driver_online_sessions`); a silent app is closed at its last position.
- `acceptance_rate` (0 to 100) on `GET /driver/earnings`: offers accepted out
  of those accepted, declined or missed over the last 7 days, whatever the
  period. Offers another driver took first are not counted.
- `next_payout` on `GET /driver/earnings`: the next weekly statement, the
  week it covers, how many days the money usually follows (when operations
  set it) and a statement still waiting to be paid. The earnings screen
  shows it under "How you are paid".

### Hand in cash (B2)

`GET /driver/cash` gives the cash the driver holds for TastyLife against
their city's limit (set per city in the admin console). Above the warning
amount, the home sheet shows **Hand in cash**: what they hold of the limit,
with a bar, what to hand in to be back at the warning amount, and where and
how (the city's own note). Above the limit it says cash orders are paused:
dispatch sends no orders paid in cash until cash is handed in, and orders
paid by mobile money still come. Reloaded with the earnings (after every
delivery) and when the home screen is pulled down.

### Busy areas (B2)

The flame button on the home map switches the busy-areas layer on and off
(off at first). `GET /driver/demand` gives busy neighbourhoods of the
driver's city by where orders are collected - never customers' addresses -
as a level 1 to 3, busy now or usually busy at this hour; an area with fewer
than three orders is left out. The server works it out every few minutes;
the app asks again as often while the layer is on.

- On the street map: orange circles, stronger the busier.
- In the sheet, always while the layer is on (and the whole layer without a
  Maps key): **Busy areas near you**, nearest first, with distances.
- The phone's position is never sent for this. Nearness is worked out on
  the phone, and only when the driver allowed the app to use their
  location; otherwise the list is **Busy areas in your city**, busiest
  first, with a line on how to see the nearest.

Tests: `test/cash_and_demand_test.dart`.

### Setting up the key (as in the customer app)

The key is never committed.

- **Android**: copy `android/local.properties.example` to
  `android/local.properties` and set `GOOGLE_MAPS_API_KEY` (or set that
  environment variable). Gradle puts it in the manifest's
  `com.google.android.geo.API_KEY`.
- **iOS**: copy `ios/Flutter/Maps.xcconfig.example` to
  `ios/Flutter/Maps.xcconfig` and set `GOOGLE_MAPS_API_KEY`. It reaches
  `Info.plist` as `GoogleMapsApiKey`, and `AppDelegate` passes it to
  `GMSServices.provideAPIKey` only when it is set.
- **Dart**: nothing to do. `--dart-define=GOOGLE_MAPS_CONFIGURED=true` is
  still accepted and forces the street map on, but the app finds the key by
  itself.

Restrict each key to the app (package name and signing SHA-1 on Android,
bundle identifier on iOS) and to the Maps SDK for that platform only.

### For the developer on the Mac (first run after this change)

The package was added on a machine without Flutter: its `pubspec.lock`
entries were copied from the customer app's lock file, so the versions match,
but nothing has been compiled yet.

1. `cd apps/driver && flutter pub get` (the lock should not change; if it does,
   commit what pub writes).
2. `flutter analyze` and `flutter test`.
3. Make the screenshots again and look at them:
   `flutter test test/driver_screens_test.dart --update-goldens`.
4. iOS: the Google Maps SDK needs iOS 15 or later. The driver app's Xcode
   project is not in the repository; when it is generated, set the
   deployment target to 15.0 (the customer app's `Podfile` uses
   `platform :ios, '15.0'`).
5. Run once with a key and once without, to see both maps.

## Screens and their states

### Home (not on a delivery) — `features/dashboard/dashboard_screen.dart`

- **Map**: the driver's position, or "Your position is not known yet."
- **Top**: the menu button, and a large **Online/Offline switch** that says
  what it does ("Go online" / "Go offline"); its knob sits left when offline
  and right when online, and it is green when online. Below it, a chip with
  what has been earned (today, or the period last chosen on the earnings
  screen); tapping it opens the earnings screen.
- **Sheet**: the status ("Offline" / "Online — waiting for an order"), then
  anything that needs attention: no signal, a message from the server, a
  delivery taken away, new driver terms, documents to renew, offers that
  cannot ring. Open, it also shows the location details. Pull down to refresh.

| State | What shows |
| --- | --- |
| Account pending, refused or suspended | No switch, no earnings chip; the sheet explains, with "My documents" where it helps |
| Offline | Switch "Go online" (black) |
| Online, waiting | Switch "Go offline" (green) |
| New driver terms waiting (G-121) | Banner in the sheet; "Go online" opens the terms first and goes online once they are accepted |
| Location missing or old | Location card in the sheet says why, with the button that fixes it |

### Offer — `features/offers/offer_screen.dart`

The map shows the driver and the restaurant joined by a straight line. A card
slides up over it with: "New order", the payout, a **countdown ring**, the trip
(restaurant and branch, address, straight-line distance from the driver, how
long the kitchen needs; then the customer's area, distance in zones and
arrival estimate), the estimate note, and the order size. **Accept** is large
and pinned at the bottom; **Decline** is smaller under it. Sound, vibration and
keeping the screen on are unchanged (`OfferAlert`). A second order for the
same trip (G-124) shows the same card with its banner.

### Active delivery — `features/delivery/delivery_screen.dart`

- **Map**: driver, restaurant, and the customer once the order is collected;
  the line goes from the driver to the current stop.
- **Top**: the order reference.
- **Sheet**, always visible: the step bar and "Step N of 6", the server's
  words for the stage in large type, then three big buttons:
  - **Navigate** — Google Maps on the current stop (restaurant, then customer).
  - **Call** — the restaurant before pickup, the customer after, using the
    numbers the server sends for the delivery (masked where masking is on).
    Hidden when there is no number.
  - **Help** — call operations, ask operations for help, and "I can't hand this
    order over" when the server allows it.
  Anything waiting for signal is listed here too.
- **Sheet, opened**: other orders on the trip, the current stop's card first,
  the order lines, the payout, "Open in Waze instead", and the note about the
  position while in another app.
- **Bottom, pinned**: one action for the next step.

| Server stage | Step shown | Action |
| --- | --- | --- |
| assigned, toRestaurant | 1 Go to the restaurant | Button with the server's words |
| atRestaurant | 2 At the restaurant | **Swipe** "I've collected the order" (cannot be undone) |
| pickedUp | 3 Picked up | Button |
| toCustomer | 4 Go to the customer | Button |
| arrived | 5 Arrived | "Enter the customer code" (opens the code sheet) |
| handover | 6 Handover code | "Enter the customer code" |
| delivered, cancelled, reassigned | none | none |

In the code sheet, "Leave at the door" (which completes the delivery without
a code) is also a swipe. Confirming with the code itself is not: the code is
the confirmation. A screen reader user confirms a swipe with a double tap.

Chat with the restaurant or the customer is not offered: the app and the API
have no chat, only calls.

### Menu

Opened from the button at the top left of home: earnings and past deliveries,
my documents, where I am paid, driver terms, language, sign out. Each opens
the same screen as before.

## Built for the road

- Main buttons are at least 64 points tall; nothing tappable is under 48.
- Black on white and white on black/green for the controls, so they read in
  full sun.
- Everything needed during a delivery is in the bottom half of the screen,
  within reach of one thumb.
- The sheet scrolls instead of cutting anything off, at the largest text
  size on a 320-point-wide phone, and the next action never scrolls away.
- Every new sentence is in English and French; Lingala falls back to French
  until it has its own words (`tool/build_ln_arb.py`).

## Tests

`test/map_first_test.dart` covers the step for every stage, which steps are
swipes, a full and a partial swipe, the screen-reader confirm, Navigate, Call,
Help and Waze, which markers the map shows before and after pickup, the sheet
opening and closing, the home switch (including the terms gate), the earnings
chip, the menu, the offer card, and that the "Map unavailable" card is used
without a key and the key comes from uncommitted configuration. Tests always
use that card; the Google map needs a phone or simulator. The screenshots in
`test/screens/` are from the old layout: see step 3 above.
