# Phone app releases and crash reports (audits G-80, CA-41, RM-42, RM-46)

## Releasing

```bash
git tag customer-v1.4.0 && git push origin customer-v1.4.0
git tag driver-v1.2.0   && git push origin driver-v1.2.0
```

`.github/workflows/mobile-release.yml` then builds, for that app:

- a **signed APK** (direct installs, Huawei AppGallery) and a **signed App
  Bundle** (Google Play), version name from the tag, build number = minutes
  since 1 January 2026 (UTC), the same rule as `scripts/mobile/build-android.sh`,
  so a store build and a tester build always install over older ones;
- checks the APK is signed with the upload key, not the debug key;
- keeps both, with their SHA-256 checksums, as a run artifact (90 days) and
  attaches them to the GitHub release of the tag.

It can also be run by hand (Actions > Mobile release > Run workflow) with an
app and a version.

Without the signing secrets it stops with a notice; it never produces a
debug-signed "release".

## Any build for testers: the script (staging report P1, P7, P8)

Builds 11 and 15 were both signed with a debug key - each Mac has its own,
so 15 would not install over 11 until the app was removed - both said
"1.1.0", and the driver APK had an x86_64 folder without Flutter's own
libraries. Build every APK that leaves a laptop with:

```bash
scripts/mobile/build-android.sh customer            # or driver
scripts/mobile/build-android.sh driver --version 1.2.0 --config apps/driver/config/staging.json
```

- **One upload key for both apps**, from `apps/<app>/android/key.properties`
  (below) or, with no such file, from these settings in the environment (a
  password manager's shell integration, or the CI secrets):

  | Setting | What |
  |---|---|
  | `TASTYLIFE_ANDROID_KEYSTORE` | Path to `tastylife-upload.jks` |
  | `TASTYLIFE_ANDROID_KEYSTORE_PASSWORD` | Its store password |
  | `TASTYLIFE_ANDROID_KEY_ALIAS` | `upload` |
  | `TASTYLIFE_ANDROID_KEY_PASSWORD` | Its key password (the store password when empty) |

  Without the key the script stops, and so does Gradle for any release
  build; nothing is ever signed with a debug key on the way out.
- **A higher build number every time**: minutes since 1 January 2026 (UTC).
- **A new version name every time** unless `--version` is given: the major
  and minor of `pubspec.yaml`, then the number of commits (e.g. `1.0.2841`).
  The name is also passed as `APP_VERSION`, which the driver app reports.
- **Checked before it is handed out**: refused if signed with a debug key,
  or if any CPU folder lacks `libflutter.so` or `libapp.so`. Both apps'
  Gradle files pack native code only for the CPUs Flutter built for
  (x86_64 included by default).

The first build signed with the upload key cannot be installed over an
older debug-signed one: testers remove the old app once.

## A customer build for testers, step by step (Mac developer)

The outside tester's staging APK (1.1.0 build 11) would not start on x86_64
phones, was signed with the public debug key, had no Firebase and no Maps
key, showed 1.0.0 in Settings and put the sign-in code on screen (QA TL-013,
TL-022, TL-023, TL-016, TL-026, TL-059). All of these come from how the APK
was built. Build it like this instead.

**Once, on the Mac:**

1. **Upload key**: get `tastylife-upload.jks` and its passwords from the
   password manager (or create it, "The Android upload key" below) and write
   `apps/customer/android/key.properties`:

   ```properties
   storeFile=/Users/you/tastylife-upload.jks
   storePassword=...
   keyAlias=upload
   keyPassword=...
   ```

   A release build without it stops with "android/key.properties is
   missing"; with a value missing or a wrong path it says which. Never pass
   `-PallowDebugSigning` for a build that leaves the team.
2. **Build settings file**: copy `apps/customer/config/example.json` to
   `apps/customer/config/staging.json` (git-ignored) and fill it in:
   `API_BASE_URL`, `APP_ENVIRONMENT=staging`, `GOOGLE_MAPS_API_KEY` (the
   staging key, restricted to `com.tastylife.customer` and the upload key's
   SHA-1: `keytool -list -v -keystore ~/tastylife-upload.jks -alias upload`),
   and either the `FIREBASE_*` values or step 3.
3. **Firebase files**: committed in `apps/firebase/` for staging and
   production (docs/ops/firebase.md). Run
   `scripts/mobile/firebase-config.sh staging` (or `production`) before
   building; it copies them into `android/app/` and `ios/Runner/` (those copies
   are git-ignored). In Xcode add `Runner/GoogleService-Info.plist` to the
   Runner target once. The app starts Firebase from the `FIREBASE_*` values
   when it has them, otherwise from these files.

   **Without them there is no push** (staging QA P13, S8: the staging builds
   had none, so the app never asked to send notifications and no phone
   token reached the server). So:
   - the script stops with a plain reason when a file is missing, is for the
     other environment, or lacks the app; `scripts/mobile/firebase-config.sh
     --check staging customer` only checks the copies already in place;
   - an Android **release build stops** when it has no Firebase settings, or
     when they are for the other environment than `APP_ENVIRONMENT` in the
     settings file (`tastylife-staging` for staging, `tastylife-prod` for
     production). Only for a local test build without push:
     `-PallowNoFirebase`;
   - the GitHub release workflow stops too instead of warning;
   - on each launch with a signed-in customer the app writes one line to the
     log starting `[push]`: `ON`, or `OFF` with the reason (no Firebase
     settings, notifications not allowed, or no push token). Read it with
     `adb logcat | grep "\[push\]"` or in Xcode's console.
   - **iPhone:** push also needs the Apple push key (.p8) uploaded in each
     Firebase project (Project settings > Cloud Messaging > Apple app
     configuration). Without it iPhones allow notifications but get no token
     (`[push] OFF ... no push token`).
4. **iPhone Maps key**: also put the key in `apps/customer/ios/Flutter/Maps.xcconfig`
   (`GOOGLE_MAPS_API_KEY = ...`, git-ignored): iOS reads it from there,
   Android from the settings file.

**Each build:**

```bash
cd apps/customer
flutter pub get            # once after pulling: package_info_plus is now listed directly
(cd ios && pod install)    # iPhone only; commit the updated ios/Podfile.lock
flutter build apk --release \
  --build-name 1.1.0 --build-number 12 \
  --dart-define-from-file=config/staging.json
```

- Do **not** pass `--target-platform` (the default includes x86_64). If you
  must, include `android-x64`; Gradle then packs native code only for the
  CPUs listed, so an x86_64 phone never finds a folder without Flutter.
- `--build-name/--build-number` is what Settings and the licences page now
  show ("1.1.0 (12)"); raise the build number every time.
- Never add `CUSTOMER_SHOW_SIMULATED_OTP=true` to a build for outside
  testers: it shows the sign-in code on screen. A build with
  `APP_ENVIRONMENT=production` refuses to start with it, and the production
  API refuses to start with `OTP_EXPOSE_IN_RESPONSES` or
  `OTP_DEMO_ACCEPT_ANY_CODE` on. For an outside tester on staging, set
  `OTP_EXPOSE_IN_RESPONSES=false` on staging and give the tester a real
  number with a working SMS provider, or a demo number you read the code
  for from the logs.
- To make a missing Maps key stop the build: add `-PrequireGoogleMaps`.

**Check the APK before sending it:**

```bash
APK=build/app/outputs/flutter-apk/app-release.apk
keytool -printcert -jarfile $APK | grep -i owner     # must not say CN=Android Debug
unzip -l $APK | grep libflutter.so                   # one per CPU folder: arm64-v8a, armeabi-v7a, x86_64
unzip -p $APK resources.arsc | strings | grep -c google_app_id   # 1 or more with google-services.json
```

**CI** (`.github/workflows/mobile-release.yml`, Actions > Mobile release >
Run workflow, or a `customer-v1.2.0` tag) does the same from secrets: the
upload key, `CUSTOMER_GOOGLE_SERVICES_JSON_BASE64` (`base64 -w0
google-services.json`) or the `FIREBASE_*` values, `GOOGLE_MAPS_API_KEY`;
it fails a debug-signed APK or a CPU folder without `libflutter.so`, and
warns when there is no Firebase at all. These builds are production
builds (`APP_ENVIRONMENT=production`).

## Graphics on low-end phones (staging QA P2)

The customer app showed a white, then black screen in BlueStacks set to
"OpenGL" graphics, and worked once BlueStacks was switched to "DirectX".

- **What the app uses:** Impeller, Flutter's current renderer, set
  explicitly in `android/app/src/main/AndroidManifest.xml`
  (`io.flutter.embedding.android.EnableImpeller` = `true`). On Android 10
  and later it draws with Vulkan where the phone's Vulkan driver works; on
  older phones, phones without Vulkan, and graphics chips Flutter has listed
  as faulty, it falls back by itself to OpenGL. Flutter's documentation says
  no action is needed for that fallback.
- **Why not Skia (the older renderer):** it is the path Flutter no longer
  improves and is phasing out; turning Impeller off would also turn off
  Flutter's own fixes for low-end chips. Keeping Impeller with its fallback
  is the safer choice for the cheap Android phones most customers use.
- **Testers on BlueStacks:** Settings > Graphics > Graphics renderer:
  **DirectX**, then restart BlueStacks. Its OpenGL mode is an emulator
  problem, not a phone one.
- **Before each public release:** open the app on two or three low-end
  phones (for example an Android Go phone, a Tecno or Itel with 2 GB of
  memory, one Android 9 phone). Check: the home screen appears, scrolling a
  menu is smooth, the map (when there is a key) and photos draw.
- **If a real phone shows the blank screen:** note its model and Android
  version, then build once with `android:value="false"` for that
  meta-data (Skia) and test the same phone. If Skia fixes it, ship with
  `false`, update `test/android_manifest_test.dart` (it checks the value
  on purpose), and report the phone to Flutter
  (https://github.com/flutter/flutter/issues, label "e: impeller") so it is
  added to Flutter's own fallback list.

## What the owner must provide

GitHub > Settings > Environments > **mobile-release** (create it): add
yourself as a **required reviewer**, limit deployments to the **tags**
`customer-v*` and `driver-v*` **and the branch `main`** (a run by hand starts
from `main`; without it that run stops at the environment), and put the
`ANDROID_KEY*` secrets there as
environment secrets, so the signing key is only handed to a release someone
approved. The other values can stay in Settings > Secrets and variables >
Actions.

| Name | Kind | What |
|---|---|---|
| `ANDROID_KEYSTORE_BASE64` | secret | The **upload key** keystore, `base64 -w0 upload.jks`. Create once: `keytool -genkey -v -keystore upload.jks -keyalg RSA -keysize 2048 -validity 10000 -alias upload`. Keep the file and its passwords in the password manager: losing it means asking Google to reset the upload key |
| `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD` | secrets | Its passwords and alias |
| `CUSTOMER_API_BASE_URL`, `DRIVER_API_BASE_URL` | variables | `https://<API_HOST>/api/v1` (a release build refuses anything not HTTPS) |
| `CUSTOMER_SENTRY_DSN`, `DRIVER_SENTRY_DSN` | secrets | One Sentry project per app (below) |
| `FIREBASE_PROJECT_ID`, `FIREBASE_MESSAGING_SENDER_ID` | variables | Firebase console > Project settings |
| `FIREBASE_ANDROID_API_KEY` | secret | Same place |
| `FIREBASE_CUSTOMER_ANDROID_APP_ID`, `FIREBASE_DRIVER_ANDROID_APP_ID` | variables | The Android app ids registered in Firebase |
| `HMS_CUSTOMER_APP_ID`, `HMS_DRIVER_APP_ID` | variables | AppGallery Connect |
| `GOOGLE_MAPS_API_KEY` | secret | Customer app maps; restrict it to the app's package and signing certificate |
| `CUSTOMER_GOOGLE_SERVICES_JSON_BASE64`, `DRIVER_GOOGLE_SERVICES_JSON_BASE64` | secrets | Optional, instead of the `FIREBASE_*` values: `base64 -w0 google-services.json` of that app (QA TL-023) |
| `SUPPORT_PHONE` | variable | The number the apps' Help screens call |
| `APP_STORE_ID` | variable | The customer app's number in App Store Connect (`https://apps.apple.com/app/id<number>`), passed as `--dart-define=APP_STORE_ID=...` to the iPhone build. Without it an iPhone told to update has no button to the App Store; Android needs nothing (Google Play by `com.tastylife.customer`) |

Also, for the stores: a Google Play developer account (with Play App
Signing turned on), a Huawei AppGallery developer account, the privacy
policy URL, store listings and screenshots.

## The Android upload key

One key per app is not needed: the customer and driver apps can share one
upload key. Create it **once**, on a trusted machine, never inside the
repository:

```bash
keytool -genkey -v -keystore ~/tastylife-upload.jks \
  -keyalg RSA -keysize 2048 -validity 10000 -alias upload
```

keytool asks for a store password, a key password and a name; keep all three
and the `.jks` file in the password manager. Losing the key means asking
Google (and Huawei) to reset the upload key, which takes days.

To build a signed release on a laptop, create `apps/driver/android/key.properties`
(and the same in `apps/customer/android/` for the customer app):

```properties
storeFile=/Users/you/tastylife-upload.jks
storePassword=...
keyAlias=upload
keyPassword=...
```

`storeFile` is an absolute path, or a path relative to `android/app/`.
`android/app/build.gradle.kts` signs release builds with it when the file
exists. Without it a release build stops ("android/key.properties is
missing"), rather than quietly signing with the public debug key; for a
local test build only, add `-PallowDebugSigning` (such a build is refused by
the stores). `key.properties`, `*.jks` and `*.keystore` are git-ignored, and
`apps/driver/test/store_assets_test.dart` fails if that ever changes.

Check which key signed an APK:

```bash
keytool -printcert -jarfile build/app/outputs/flutter-apk/app-release.apk
```

CI does the same from the `ANDROID_KEYSTORE_*` secrets above.

## Release-readiness of the apps

| | Customer | Driver |
|---|---|---|
| Android application id | `com.tastylife.customer` (final - never change after the first upload) | `com.tastylife.driver` |
| iOS bundle id | `com.hagobsarkissian.tastylife` (`apps/customer/ios/Flutter/AppGroup.xcconfig`) | `com.tastylife.driver` |
| Android name | TastyLife | TastyLife Driver |
| iOS name | TastyLife (fixed in this change; was "Customer") | TastyLife Driver (was "Driver") |
| Launcher icon | Generated by `flutter_launcher_icons` - check it is the final brand artwork | Generated by `flutter_launcher_icons` (Android and iPhone) from `assets/icon/`: the customer app's TastyLife mark on white instead of orange, so the two apps look different. Replace with designer artwork when there is some, then `dart run flutter_launcher_icons`. It writes the iPhone icons, then stops at the missing Xcode project (expected); delete the `Icon-App-50x50`, `-57x57` and `-72x72` files it adds, which the asset catalogue does not list |
| Forced update | Yes: at launch the app asks `/app/version`; below `CUSTOMER_APP_MINIMUM_VERSION` it shows only "Please update", with a button to the store | Yes, the same with `DRIVER_APP_MINIMUM_VERSION` |
| Suggested update | Yes: below `CUSTOMER_APP_LATEST_VERSION` a banner above the tabs offers Update or Later (back on the next launch) | No |
| Crash reports | Yes: Sentry with a DSN, and Firebase Crashlytics in release builds with the Firebase settings (below) | Yes, the same (close-out B3); reports carry a code made from the driver id, never the id |

### Delivery offers on a locked phone (RM-47)

The Driver app shows a new offer itself on Android: a "Delivery offers"
notification channel at high importance, a sound that repeats until the
driver looks, a long vibration, and full screen over the lock screen. The
app declares `USE_FULL_SCREEN_INTENT`. Google Play asks about it in the
Play Console (App content > Full-screen intent): answer that it is used for
time-critical delivery requests. On Android 14 and later Play does not grant
it by default to apps that are not calling or alarm apps; the dashboard then
shows a card that opens the setting for the driver, and until it is allowed
an offer is an ordinary heads-up notification with the same sound.

The minimum versions are now passed to the API by `deploy/compose.yml`
(they were in the API's configuration but never reached the containers).
Raise a minimum only once the new version is live in **both** stores; raise
`CUSTOMER_APP_LATEST_VERSION` when a release is live to suggest it.

## iPhone

Not built by CI yet, for two reasons the owner must resolve:

1. **The Xcode project is not in the repository** (`ios/Runner.xcodeproj` is
   git-ignored), so nothing can build an iPhone app from a clean checkout.
   Remove that line from `.gitignore` and commit the project from the Mac
   that has it, with the bundle ids `com.hagobsarkissian.tastylife` (customer,
   set once in `apps/customer/ios/Flutter/AppGroup.xcconfig` with its widget
   extension and App Group - [ios-live-activity.md](ios-live-activity.md))
   and `com.tastylife.driver`.
2. **Apple secrets**: an Apple Developer account (99 USD/year); a
   distribution certificate as `APPLE_CERTIFICATE_P12_BASE64` and
   `APPLE_CERTIFICATE_PASSWORD`; a provisioning profile per app
   (`APPLE_PROVISIONING_PROFILE_BASE64`, or App Store Connect API keys
   `APP_STORE_CONNECT_KEY_ID`, `..._ISSUER_ID`, `..._KEY_BASE64` for automatic
   signing); the APNs key uploaded in Firebase; the Firebase iOS settings
   (`FIREBASE_IOS_API_KEY`, `FIREBASE_IOS_APP_ID`, `FIREBASE_IOS_BUNDLE_ID`).

Both apps need **iOS 15 or later**: Firebase's Swift packages
(firebase_messaging 17) refuse a lower target, and the archive stops with
"requires minimum platform version 15.0". Set `IPHONEOS_DEPLOYMENT_TARGET =
15.0` in each `Runner.xcodeproj` (and `platform :ios, '15.0'` in the
Customer app's Podfile) before committing the projects.

For the Customer app, also create the widget extension (Live Activity on
the lock screen and in the Dynamic Island, home screen widget) and set up
the App Group and the APNs key: step by step in
[ios-live-activity.md](ios-live-activity.md).

For the Driver app, also add in Xcode: Signing & Capabilities > + Push
Notifications, + Background Modes > Remote notifications, and + **Time
Sensitive Notifications** (entitlement
`com.apple.developer.usernotifications.time-sensitive`). Delivery offers are
sent as time-sensitive alerts so they come through a Focus mode; without the
capability iOS delivers them as ordinary alerts.

The workflow's `ios` job checks both and says which is missing. With both
in place it moves to a `macos-latest` runner: install the certificate into
a temporary keychain, the profile into `~/Library/MobileDevice/Provisioning
Profiles`, then `flutter build ipa --release --export-options-plist=...` and
upload the `.ipa` with `xcrun altool` or the App Store Connect API.

## Crash reports

Both apps report uncaught Flutter and Dart errors to Sentry when built with
`--dart-define=SENTRY_DSN=<dsn>` (the release workflow passes
`CUSTOMER_SENTRY_DSN` / `DRIVER_SENTRY_DSN`). Without a DSN nothing is sent
and nothing changes.

Each report carries the release (`customer@1.4.0`), the environment
(`APP_ENVIRONMENT`, `production` by default), the error and its stack, and
the phone's system name. Nothing about the person: no user id, phone number,
address or request.

It is implemented in `packages/tastylife_push` (`CrashReporter`), speaking
Sentry's own protocol over HTTPS, rather than with the `sentry_flutter`
package: that package could not be added and its lock files resolved while
this was built (no access to pub.dev, and CI unavailable). Switching later
is one file in each app's `main.dart`. What `sentry_flutter` adds on top:
**native crashes** (a fault in Kotlin, Swift or a plugin's native code),
breadcrumbs, and app-start performance. Add it when CI is back:

```yaml
# apps/customer/pubspec.yaml and apps/driver/pubspec.yaml
  sentry_flutter: ^9.0.0
```

then `flutter pub get`, commit both `pubspec.lock` files, and replace
`CrashReporter.install(...)` with `SentryFlutter.init((o) => o..dsn = dsn
..release = ... ..environment = ...)` around `runApp`.

Create the Sentry projects at sentry.io (one per app, platform "Flutter"),
and set an alert rule "a new issue is seen" to the team channel.

### Firebase Crashlytics (customer app RM-42, driver app close-out B3)

Both apps work the same way; the driver app also runs inside a guarded zone
and ties reports to a code made from the driver id (docs/ops/firebase.md).
The customer app also reports to Firebase Crashlytics (free, part of the
Firebase project push already uses). It adds what the Sentry reporter cannot
see: **native crashes** (Kotlin, Swift, a plugin's native code) and the
crash-free numbers in the Firebase console.

It starts only in a **release build** that has the Firebase settings for its
platform, the same `--dart-define`s push uses (`FIREBASE_PROJECT_ID`,
`FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_ANDROID_API_KEY`,
`FIREBASE_ANDROID_APP_ID`, and for iPhones `FIREBASE_IOS_API_KEY`,
`FIREBASE_IOS_APP_ID`, `FIREBASE_IOS_BUNDLE_ID`). Debug runs, tests and
builds without those settings send nothing: collection is off in
`AndroidManifest.xml` (`firebase_crashlytics_collection_enabled`) and
`Info.plist` (`FirebaseCrashlyticsCollectionEnabled`), and
`lib/services/crash_reporting.dart` turns it on only under those conditions.
Or, instead of those values, the app's `google-services.json` /
`GoogleService-Info.plist` (above, QA TL-023). No user id
is set: a report carries the error, the app version, the phone model and
system and Crashlytics' random installation id, as the privacy policy says.

To see reports: Firebase console > Crashlytics, pick the customer app and
"Enable Crashlytics" once. Then, for readable stack traces:

- **Android**: the Crashlytics Gradle plugin is not applied (it expects the
  Firebase files at build time, which a plain checkout only has after
  `scripts/mobile/firebase-config.sh`), so
  `res/values/crashlytics.xml` sets `com.crashlytics.RequireBuildId` to
  false; without it the SDK would refuse to start and take the app with it.
  Dart stacks read fine. Kotlin/Java frames in a release build are shrunk by
  R8; to read them, apply `com.google.firebase.crashlytics` (with
  `com.google.gms.google-services` and the app's `google-services.json`) in
  `android/app/build.gradle.kts` and remove `crashlytics.xml`, or upload
  `build/app/outputs/mapping/release/mapping.txt` with the Firebase CLI.
- **iPhone**: upload the dSYMs of each App Store build, either with the
  Crashlytics "Run Script" build phase in Xcode
  (`"${PODS_ROOT}/FirebaseCrashlytics/run"`, or the Swift package's `run`
  script) or with `firebase crashlytics:symbols:upload` from the archive.
  `pod install` on the Mac adds the FirebaseCrashlytics pod to
  `ios/Podfile.lock`; commit it with the Xcode project.
