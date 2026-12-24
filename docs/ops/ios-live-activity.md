# iPhone: the order on the lock screen, the Dynamic Island and the home screen

How every live surface stays current while the app is closed, and the
server settings each needs, is in [live-updates.md](live-updates.md).

What the customer sees while an order is on its way:

- **Live Activity** (iOS 16.1 and later): the order card on the lock screen
  and, on iPhones that have one, in the Dynamic Island, laid out like
  HungerStation's, on frosted glass (see "The card" below). Tapping it,
  or its "Track order" button, opens the order.
- **Home screen widget** (small and medium): the current order in the same
  layout, or "No active order" with an Order button.

## The card (Live Activity v2)

After the first build on a phone the card only showed "Burger Lab /
TL-3Z6MEN / Sent to the restaurant" and a thin bar, and the Dynamic Island a
bag and "10%". It now follows HungerStation's layout:

```
Burger Lab                                        [TastyLife logo]
Burger Lab is preparing your order
02:29 – 02:44                                     [On time]
[==========][=====     ][          ]
(P) Papy   TVS Apache | KN 1234 AB                [Track order]
```

**Glass.** On the lock screen the card is frosted glass: a see-through dark
tint (`Color.tastyGlass`) that the lock screen blurs over the wallpaper, with
white text and TastyLife orange for the bar, "On time" and "Track order",
the same colours as the Dynamic Island, which Apple always draws black. The
home screen widget cannot blur the wallpaper, so it gets the same warm dark
glass colours (`LinearGradient.tastyGlass`); on iOS 26 with the Clear or
Tinted look the system replaces it with its own glass.

- **Top row**: the restaurant's name, and the TastyLife logo on the right.
- **Sentence**: the same words as the app's order card ("Waiting for Burger
  Lab to accept your order", "Burger Lab is preparing your order", "Your
  order is on the way"...), from the app or, while the app is closed, from
  the server in the language the card was started in.
- **Arrival window** in large bold type, in the phone's 12- or 24-hour clock
  - the same two times as the app's order card (the server's rule: from the
  five-minute mark at or before the estimate minus five minutes, for fifteen
  minutes). No time is shown without an estimate.
- **"On time" / "Running late"** on the right, only when the server has an
  estimate ("late" once the window has passed).
- **Three-part bar**: the parts are the gaps between sent, preparing, on the
  way and delivered. Earlier parts are full, the current one partly filled
  (for example "ready" is two thirds of the second part).
- **Bottom row**: once a driver is assigned, their initial in a circle (there
  are no customer-facing driver photos yet; the field `driverAvatar` is
  there for when there are), first name and "model | plate" when on file.
  Before a driver: the restaurant's logo and the order reference. "Track
  order" on the right opens the order.
- **Dynamic Island**: compact = the restaurant's logo (rounded; the TastyLife
  logo when the restaurant has none) and the latest arrival time ("11:45"),
  or a short status ("Preparing", "On the way") before there is one; minimal
  = the logo; expanded = the same content as the lock-screen card.
- **Home screen widget**: medium = the whole card; small = everything but
  the bottom row (a small widget can only be tapped as a whole).

**Logos.** A Live Activity cannot download or even load an image while it is
drawn. When the card starts (and when the widget is updated) the app copies
the restaurant's logo and the TastyLife logo - both bundled with the app -
into the App Group's `CardImages` folder, made small (120 px), and passes the
file names in the card's attributes. The server's updates reuse them; they
never carry images.

The restaurant's own logo, uploaded on the owner portal, comes first
(close-out): the order carries `restaurant_logo_url` (a small JPEG, at least
120 px wide), and just before the card starts the app downloads it into
`CardImages/downloaded/` (`lib/services/card_logo_store.dart`): https only,
an image only, at most 256 KB, given up after 5 seconds, and kept for 7 days
so the next order from the same restaurant does not download it again.
`CardImageStore.store(downloaded:)` in `LiveActivityBridge.swift` reads that
file, makes it small and hands it to the card. When there is no logo
address, no App Group, no signal or the file is refused, the logo bundled
with the app is used, and when there is none of those either, the TastyLife
logo. The home screen widget still uses the bundled logos only.

To check on a phone: order from a restaurant with an uploaded logo and no
bundled one; the lock-screen card shows the uploaded logo. If the download
fails (for example the logo address is wrong, or the phone loses signal just
as the order is placed at a restaurant not ordered from in the last week),
the card still starts, with the bundled or TastyLife logo.

**The App Group must be shared by the app and the extension.** Without it
the widget and the Live Activity cannot see the logos or the widget's order:
the card then shows a bag symbol instead of logos and the widget says "No
active order" (the app also writes "the App Group ... is not shared with this
app" in Xcode's console when the first card starts).

## Bundle ids and the App Group: one place

| | Value | Where it comes from |
| --- | --- | --- |
| Customer app (iPhone) | `com.hagobsarkissian.tastylife` | `CUSTOMER_BUNDLE_ID` |
| Widget extension | `com.hagobsarkissian.tastylife.OrderWidgets` | `WIDGET_BUNDLE_ID` = `$(CUSTOMER_BUNDLE_ID).OrderWidgets` |
| App Group | `group.com.hagobsarkissian.tastylife` | `APP_GROUP_ID` = `group.$(CUSTOMER_BUNDLE_ID)` |
| Driver app (iPhone) | `com.tastylife.driver` | the Driver project |
| Customer app (Android) | `com.tastylife.customer` | unchanged, never changes |

All three customer values are set in **`apps/customer/ios/Flutter/AppGroup.xcconfig`**,
and nowhere else:

- `Debug.xcconfig` and `Release.xcconfig` include it, so the app (Runner)
  has the settings; the widget extension uses it as its own base
  configuration (step 4 below).
- Both entitlements files list the group as `$(APP_GROUP_ID)`; Xcode fills
  it in when it signs.
- Both `Info.plist` files carry it as `TastyLifeAppGroupId`; the Swift code
  (`TastyAppGroup.id`) reads that key, so the app and the extension always
  open the same group.
- The Dart side asks for it on the `tastylife/live_activity` channel
  (`appGroup` -> `{id, reachable}`) before the first card, and says in the
  log when the group is not really shared with the app.
- The server's Live Activity topic is
  `<APNS_CUSTOMER_BUNDLE_ID>.push-type.liveactivity`; `APNS_CUSTOMER_BUNDLE_ID`
  defaults to `com.hagobsarkissian.tastylife` (push service, `deploy/.env`).

To move the app to another bundle id, change the one line
`CUSTOMER_BUNDLE_ID` and the server's `APNS_CUSTOMER_BUNDLE_ID` together. (An
Xcode setting cannot cut "group." off a value, which is why the line is the
bundle id and the group is made from it; `APP_GROUP_ID` can still be set on
its own if the group must have another name.) A test
(`apps/customer/test/native_order_card_test.dart`) fails if a written-out
group id creeps back into the entitlements or the Info.plist files, or if the
Swift, Dart and server defaults stop agreeing.

Do **not** type the group in Xcode's App Groups list (Signing &
Capabilities): that writes the id out in the entitlements file in place of
`$(APP_GROUP_ID)`. If Xcode rewrote it, put `$(APP_GROUP_ID)` back.

**What the server sends** (`LiveActivities::contentState`, the same names in
the app's `toActivityState` and Swift's `OrderCardState`): `restaurant`,
`headline` (the sentence), `status`, `step`, `stepFraction`, `etaFrom`,
`etaTo` (seconds since 1970), `onTime`, `driverName`, `vehicleModel`, `plate`,
`driverAvatar`, `reference`, `deepLink`. The driver's vehicle is read through
the Drivers module's port (`Domain\Drivers\DriverCards`). Swift decodes it
leniently: a missing field takes a plain default instead of the whole update
being dropped.

Android follows the same layout as closely as it allows: the home screen
widget and the ongoing order notification are drawn by the app's own code
(`OrderCardViews.kt`, custom views), also from the order push while the app is
closed (`OrderPushReceiver`).

The Swift code is in the repository. The Xcode project is not (see
[mobile-release.md](mobile-release.md), "iPhone"), so whoever has the Mac
creates the widget target once and adds these files to it. This page is that
checklist. Allow about an hour.

## What is in the repository

| File | Target | What it does |
| --- | --- | --- |
| `apps/customer/ios/Flutter/AppGroup.xcconfig` | **Runner and OrderWidgets** | The bundle ids and the App Group (above) |
| `apps/customer/ios/Shared/OrderActivityAttributes.swift` | **Runner and OrderWidgets** | What the card shows (`OrderCardState`, the Live Activity's content state), the App Group (read from the Info.plist) and its logo folder, the widget's saved state, the links |
| `apps/customer/ios/Runner/LiveActivityBridge.swift` | Runner | Starts, updates and ends the card for the app; copies the logos into the App Group (`CardImageStore`); writes the widget's state |
| `apps/customer/ios/Runner/AppDelegate.swift` | Runner | Connects the bridge (already edited) |
| `apps/customer/ios/Runner/Info.plist` | Runner | `NSSupportsLiveActivities`, the `tastylife` link scheme, `FlutterDeepLinkingEnabled` (already edited) |
| `apps/customer/ios/Runner/Runner.entitlements` | Runner | Push notifications and the App Group (`$(APP_GROUP_ID)`) |
| `apps/customer/ios/OrderWidgets/OrderWidgetsBundle.swift` | OrderWidgets | The extension's entry point, brand colours |
| `apps/customer/ios/OrderWidgets/OrderCardView.swift` | OrderWidgets | The card's layout, shared by the lock screen, the expanded Dynamic Island and the home screen widget |
| `apps/customer/ios/OrderWidgets/OrderLiveActivity.swift` | OrderWidgets | The lock screen card and the Dynamic Island (compact, minimal, expanded) |
| `apps/customer/ios/OrderWidgets/CurrentOrderWidget.swift` | OrderWidgets | The home screen widget |
| `apps/customer/ios/OrderWidgets/Info.plist` | OrderWidgets | The extension's settings |
| `apps/customer/ios/OrderWidgets/OrderWidgets.entitlements` | OrderWidgets | The App Group (`$(APP_GROUP_ID)`) |
| `apps/customer/ios/OrderWidgets/{en,fr}.lproj/Localizable.strings` | OrderWidgets | The widget's few words of its own, in English and French |

## Steps on the Mac

1. **Open** `apps/customer/ios/Runner.xcworkspace` (after `flutter pub get`
   and `pod install` in `apps/customer/ios`).
2. **Create the extension.** File > New > Target > **Widget Extension**.
   - Product name: `OrderWidgets`. Bundle id: anything for now (step 4
     sets it to `$(WIDGET_BUNDLE_ID)`).
   - Tick **Include Live Activity**; untick "Include Configuration App
     Intent".
   - When asked to activate the scheme, say yes.
   Xcode creates a folder `OrderWidgets` with sample files: **delete the
   sample Swift files** it made (Move to Trash), then **add the repository's
   files**: right-click the OrderWidgets group > Add Files to "Runner" >
   select everything in `apps/customer/ios/OrderWidgets` (all Swift files,
   including `OrderCardView.swift`,
   `Info.plist`, `OrderWidgets.entitlements`, the `en.lproj` and `fr.lproj`
   folders), target **OrderWidgets** only.
3. **Add the shared file to both targets.** Add
   `apps/customer/ios/Shared/OrderActivityAttributes.swift` with **both**
   Runner and OrderWidgets ticked. Add `Runner/LiveActivityBridge.swift` to
   **Runner** only.
4. **Extension settings**:
   - Project > Info > Configurations: for **each** configuration (Debug,
     Release, Profile) set the OrderWidgets line to
     `OrderWidgets/OrderWidgets.xcconfig` (add it to the project first, no
     target, if it is not in the list). It includes both Flutter's generated
     values and `Flutter/AppGroup.xcconfig`. Leave Runner on Debug / Release
     as Flutter made it.
   - OrderWidgets target > Build Settings > Product Bundle Identifier:
     `$(WIDGET_BUNDLE_ID)` (it must show
     `com.hagobsarkissian.tastylife.OrderWidgets`).
   - iOS Deployment Target: **16.1**.
   - Info.plist File: `OrderWidgets/Info.plist`.
   - Code Signing Entitlements: `OrderWidgets/OrderWidgets.entitlements`.
   - Swift Language Version: **5**.
   - Versions: set Marketing Version to `$(FLUTTER_BUILD_NAME)` and Current
     Project Version to `$(FLUTTER_BUILD_NUMBER)`, so the extension's version
     always matches the app's (the App Store refuses a mismatch). Those two
     come from Flutter's generated settings: set the extension's
     configurations (Project > Info > Configurations, OrderWidgets row) to
     `OrderWidgets/OrderWidgets.xcconfig`, which includes them. Without it
     the extension's Info.plist has an empty version.
   - Localizations: make sure English and French are both listed (Project >
     Info > Localizations) and that `Localizable.strings` shows both.
5. **App settings** (Runner target):
   - Product Bundle Identifier: `$(CUSTOMER_BUNDLE_ID)` (it must show
     `com.hagobsarkissian.tastylife`; a value typed in the target wins over
     the xcconfig file).
   - Code Signing Entitlements: `Runner/Runner.entitlements`.
   - Signing & Capabilities: **+ Push Notifications**. The App Groups
     capability shows up by itself from the entitlements file (in both
     targets) with `group.com.hagobsarkissian.tastylife`; leave its list
     alone (see "one place" above). If it shows in red, register the group
     in step 6.
   - Build Phases > Link Binary With Libraries: **+ ActivityKit.framework**,
     status **Optional** (the app still runs on iOS 15, where ActivityKit
     does not exist).
   - Build Phases: Xcode added "Embed Foundation Extensions" with
     `OrderWidgets.appex`. Drag that phase **above** "Thin Binary" and "Run
     Script", or the build stops with "Cycle inside Runner".
6. **Apple Developer account** (developer.apple.com > Certificates, IDs &
   Profiles):
   - Identifiers > App Groups: `group.com.hagobsarkissian.tastylife`.
   - The App ID `com.hagobsarkissian.tastylife` has Push Notifications and
     App Groups (with that group) switched on; a second App ID
     `com.hagobsarkissian.tastylife.OrderWidgets` has App Groups (same
     group). With automatic signing Xcode usually does this itself.
   - A provisioning profile for each, if signing is manual (the release
     workflow needs both - see mobile-release.md).
7. **The push key for the server** (only once for the account): Keys > + >
   **Apple Push Notifications service (APNs)**. Download the `.p8` file -
   Apple lets you download it only once. Note its **Key ID** and your **Team
   ID** (top right of the developer site). On the server:
   - copy the file to `deploy/secrets/apns.p8`;
   - in `deploy/.env`: `APNS_KEY_PATH=/run/secrets/tastylife/apns.p8`,
     `APNS_KEY_ID=...`, `APNS_TEAM_ID=...`, and
     `APNS_CUSTOMER_BUNDLE_ID=com.hagobsarkissian.tastylife` (the default;
     it must be the app's bundle id, or Apple answers
     "DeviceTokenNotForTopic" and the card stops moving while the app is
     closed);
   - restart the push service (`docker compose up -d push-notifications`).
   The same key can also be uploaded to Firebase for ordinary notifications.
8. **Commit** the Xcode project changes (`project.pbxproj`, the new
   target's scheme) together with the Runner project, as mobile-release.md
   describes.

## Checking it on a phone

None of this can be checked without an iPhone. On a real iPhone 14 Pro or
later (Dynamic Island) with iOS 16.1+, a build pointing at a test server:

1. Place an order. The card appears on the lock screen (lock the phone) and
   in the Dynamic Island (go to the home screen). There is no second,
   ordinary notification card.
2. Long-press the Dynamic Island: the expanded view shows the same card as
   the lock screen. The compact view shows the restaurant's logo on the left
   and the arrival time (or "Preparing" / "On the way") on the right.
   Before a driver: restaurant logo and TL-... reference in the bottom row;
   once assigned: initial, first name, "model | plate".
3. **Close the app** (swipe it away). Move the order on from the restaurant
   portal: accept, ready, then have the driver pick up. The card changes
   within a few seconds each time - this is the server's push. If it does
   not, check the push service's log for `apns` and the settings in step 7
   (`DeviceTokenNotForTopic`: `APNS_CUSTOMER_BUNDLE_ID` is not the app's
   bundle id; `BadDeviceToken`: `APNS_ENVIRONMENT` should be `sandbox` for a
   build run from Xcode).
4. Deliver the order. The card says "Delivered" with a full bar and goes away
   after 15 minutes.
5. Tap the card: the app opens on that order.
6. Add the **TastyLife** widget to the home screen (small and medium). It
   shows the order while one is on its way, and "No active order" with an
   Order button otherwise. Tapping it opens the order, or the app.
7. Switch the app to French: the next card and the widget are in French.
8. Settings > TastyLife > Live Activities off: the app falls back to its
   ordinary notification card.

## How it fits together

```
app (Dart)  ── tastylife/live_activity ──►  LiveActivityBridge.swift ──► ActivityKit ──► lock screen / Dynamic Island
    ▲                                                │ push token
    └──────────── pushToken ◄────────────────────────┘
    │ PUT /customer/orders/{order}/live-activity
    ▼
API ── on every order / delivery change ── SendLiveActivityUpdate ──► Kafka ──► push service ──► Apple (liveactivity) ──► the card
app (Dart)  ── tastylife/order_widget ──►  App Group ──► CurrentOrderWidget (home screen)
```

The card's fields (listed under "What the server sends") are written by the
app and by the API in the same shape and order; a test
(`apps/customer/test/native_order_card_test.dart`) checks the Swift, Dart,
Kotlin and PHP names agree, and the API's own test checks its order. Change
them all together.

**Already built once?** After pulling this change:

1. Add the new file `OrderWidgets/OrderCardView.swift` to the
   **OrderWidgets** target (right-click the OrderWidgets group > Add Files,
   target OrderWidgets only).
2. Make sure the OrderWidgets configuration file for Debug, Release and
   Profile is `OrderWidgets/OrderWidgets.xcconfig`, which now includes
   `Flutter/AppGroup.xcconfig` (step 4). Set the two Product Bundle Identifiers to
   `$(CUSTOMER_BUNDLE_ID)` (Runner) and `$(WIDGET_BUNDLE_ID)`
   (OrderWidgets) (steps 4 and 5).
3. The group is now `group.com.hagobsarkissian.tastylife` (it was
   `group.com.tastylife.customer`, which did not belong to the app's bundle
   id). Check both targets' Signing & Capabilities show it, register it on
   the developer site if Xcode asks (step 6), and set
   `APNS_CUSTOMER_BUNDLE_ID` on the server (step 7).
4. Delete the app from the phone once (the widget's saved order and logos
   were in the old group), remove any order card still on the lock screen,
   and build again.
