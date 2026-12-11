# iPhone: the order on the lock screen, the Dynamic Island and the home screen

What the customer sees while an order is on its way:

- **Live Activity** (iOS 16.1 and later): the order card on the lock screen
  and, on iPhones that have one, in the Dynamic Island - stage, arrival time,
  driver's first name, restaurant, a progress bar, in TastyLife's orange.
  Tapping it opens the order.
- **Home screen widget** (small and medium): the current order, or "No
  active order" with an Order button.

The Swift code is in the repository. The Xcode project is not (see
[mobile-release.md](mobile-release.md), "iPhone"), so whoever has the Mac
creates the widget target once and adds these files to it. This page is that
checklist. Allow about an hour.

## What is in the repository

| File | Target | What it does |
| --- | --- | --- |
| `apps/customer/ios/Shared/OrderActivityAttributes.swift` | **Runner and OrderWidgets** | What the card shows (`ContentState`), the App Group id, the widget's saved state, the links |
| `apps/customer/ios/Runner/LiveActivityBridge.swift` | Runner | Starts, updates and ends the card for the app; writes the widget's state |
| `apps/customer/ios/Runner/AppDelegate.swift` | Runner | Connects the bridge (already edited) |
| `apps/customer/ios/Runner/Info.plist` | Runner | `NSSupportsLiveActivities`, the `tastylife` link scheme, `FlutterDeepLinkingEnabled` (already edited) |
| `apps/customer/ios/Runner/Runner.entitlements` | Runner | Push notifications and the App Group |
| `apps/customer/ios/OrderWidgets/OrderWidgetsBundle.swift` | OrderWidgets | The extension's entry point, brand colours |
| `apps/customer/ios/OrderWidgets/OrderLiveActivity.swift` | OrderWidgets | The lock screen card and the Dynamic Island (compact, minimal, expanded) |
| `apps/customer/ios/OrderWidgets/CurrentOrderWidget.swift` | OrderWidgets | The home screen widget |
| `apps/customer/ios/OrderWidgets/Info.plist` | OrderWidgets | The extension's settings |
| `apps/customer/ios/OrderWidgets/OrderWidgets.entitlements` | OrderWidgets | The App Group |
| `apps/customer/ios/OrderWidgets/{en,fr}.lproj/Localizable.strings` | OrderWidgets | The widget's few words of its own, in English and French |

## Steps on the Mac

1. **Open** `apps/customer/ios/Runner.xcworkspace` (after `flutter pub get`
   and `pod install` in `apps/customer/ios`).
2. **Create the extension.** File > New > Target > **Widget Extension**.
   - Product name: `OrderWidgets`. Bundle id:
     `com.tastylife.customer.OrderWidgets`.
   - Tick **Include Live Activity**; untick "Include Configuration App
     Intent".
   - When asked to activate the scheme, say yes.
   Xcode creates a folder `OrderWidgets` with sample files: **delete the
   sample Swift files** it made (Move to Trash), then **add the repository's
   files**: right-click the OrderWidgets group > Add Files to "Runner" >
   select everything in `apps/customer/ios/OrderWidgets` (Swift files,
   `Info.plist`, `OrderWidgets.entitlements`, the `en.lproj` and `fr.lproj`
   folders), target **OrderWidgets** only.
3. **Add the shared file to both targets.** Add
   `apps/customer/ios/Shared/OrderActivityAttributes.swift` with **both**
   Runner and OrderWidgets ticked. Add `Runner/LiveActivityBridge.swift` to
   **Runner** only.
4. **Extension settings** (OrderWidgets target > Build Settings):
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
   - Code Signing Entitlements: `Runner/Runner.entitlements`.
   - Signing & Capabilities: **+ Push Notifications**, **+ App Groups** with
     `group.com.tastylife.customer` (the same in the OrderWidgets target:
     **+ App Groups**, same group). Xcode registers the group with Apple.
   - Build Phases > Link Binary With Libraries: **+ ActivityKit.framework**,
     status **Optional** (the app still runs on iOS 15, where ActivityKit
     does not exist).
   - Build Phases: Xcode added "Embed Foundation Extensions" with
     `OrderWidgets.appex`. Drag that phase **above** "Thin Binary" and "Run
     Script", or the build stops with "Cycle inside Runner".
6. **Apple Developer account** (developer.apple.com > Certificates, IDs &
   Profiles):
   - The App ID `com.tastylife.customer` has Push Notifications and App
     Groups switched on; a second App ID `com.tastylife.customer.OrderWidgets`
     has App Groups. With automatic signing Xcode does this itself.
   - A provisioning profile for each, if signing is manual (the release
     workflow needs both - see mobile-release.md).
7. **The push key for the server** (only once for the account): Keys > + >
   **Apple Push Notifications service (APNs)**. Download the `.p8` file -
   Apple lets you download it only once. Note its **Key ID** and your **Team
   ID** (top right of the developer site). On the server:
   - copy the file to `deploy/secrets/apns.p8`;
   - in `deploy/.env`: `APNS_KEY_PATH=/run/secrets/tastylife/apns.p8`,
     `APNS_KEY_ID=...`, `APNS_TEAM_ID=...`;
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
2. Long-press the Dynamic Island: the expanded view shows the restaurant,
   the stage, the arrival time once there is one, the progress bar and, once
   assigned, the driver's first name.
3. **Close the app** (swipe it away). Move the order on from the restaurant
   portal: accept, ready, then have the driver pick up. The card changes
   within a few seconds each time - this is the server's push. If it does
   not, check the push service's log for `apns` and the settings in step 7.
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

The card's fields (`headline`, `status`, `progress`, `etaEpoch`,
`driverName`) are written by the app and by the API in the same shape; a test
(`apps/customer/test/native_order_card_test.dart`) checks the Swift, Dart and
PHP names agree. Change all three together.
