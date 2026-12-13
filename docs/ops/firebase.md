# Firebase (push notifications, Crashlytics, Analytics)

Set up on 12 Dec 2026 in the owner's Google account.

| Environment | Firebase project | Project ID | Sender ID |
|---|---|---|---|
| Staging | TastyLife Staging | `tastylife-staging` | 865367852559 |
| Production | TastyLife | `tastylife-prod` | 569355641613 |

Each project has four apps:

| App | Platform | ID |
|---|---|---|
| Customer | Android | `com.tastylife.customer` |
| Driver | Android | `com.tastylife.driver` |
| Customer | iPhone | `com.hagobsarkissian.tastylife` |
| Driver | iPhone | `com.tastylife.driver` |

Cloud Messaging API (V1) is on and the old (legacy) API is off. Analytics is
on; Gemini in Firebase is off.

## The app settings files (in this repository)

`apps/firebase/<staging|production>/` holds `google-services.json` (both
Android apps) and `customer-ios/` and `driver-ios/GoogleService-Info.plist`.
Their keys are public by design: they ship inside every app, and Google
limits them to these app ids. They are committed so that every build gets
them; the secret scanner allows this folder (`.gitleaks.toml`).

Before building, pick the environment:

```bash
scripts/mobile/firebase-config.sh staging      # test builds
scripts/mobile/firebase-config.sh production   # store builds
```

This copies the files to `apps/<app>/android/app/` and `apps/<app>/ios/Runner/`
(those copies are git-ignored). In Xcode, add `Runner/GoogleService-Info.plist`
to the Runner target once (tick "Copy items if needed" off, target Runner on).
The GitHub release build uses the production file when no
`*_GOOGLE_SERVICES_JSON_BASE64` secret is set.

## Crash reports (Crashlytics)

Both apps (customer RM-42; driver close-out B3) send crashes to Crashlytics,
beside Sentry when the build has `--dart-define=SENTRY_DSN=...`.

- **Release builds only**, and only with Firebase settings (the files above,
  or the `FIREBASE_*` dart-defines). Debug runs and tests send nothing.
  Collection is off in the Android manifest and Info.plist until the app turns
  it on (`lib/services/crash_reporting.dart`).
- Flutter errors, uncaught Dart errors, and native crashes. The driver app
  also runs everything in a guarded zone, so an error that escapes every
  other handler is still reported (to Crashlytics and Sentry).
- **No personal data.** Customer reports have no user id. Driver reports
  carry a code made from the driver id (SHA-256 with a fixed prefix, first 32
  characters), never the id, name or phone number. To find the driver behind a
  code, compute the same code for the ids in our database.
- Readable native stack traces need the Crashlytics Gradle plugin or a mapping
  upload (Android) and dSYM upload (iPhone): see docs/ops/mobile-release.md,
  "Crash reports". Without them Dart stacks are still readable.
- Where: Firebase console > TastyLife (or TastyLife Staging) > Crashlytics,
  then the app.

## Analytics

Product analytics in both apps (close-out B3), through one small facade per
app (`lib/services/analytics.dart`). The full event list, with what each
event carries, is [docs/events/client-events.md](../events/client-events.md).

- **Only with the person's yes** to "Help improve the app" (consent purpose
  `analytics`). Before an answer, events wait in memory only; a no stops
  everything and deletes the phone's analytics id.
- Release builds with Firebase settings only.
- Automatic collection, the advertising id and ad personalisation are off in
  the Android manifest and Info.plist; the Android AD_ID permission is
  removed. In the Play Console data safety form: analytics data, collected
  with consent, not shared, not used for ads. Answer "no" to "does your app
  use an advertising ID".
- Where: Firebase console > Analytics > Events (events show within a day;
  for live checks use DebugView with
  `adb shell setprop debug.firebase.analytics.app com.tastylife.customer` on a
  release build of a phone that said yes).

**Packages.** `firebase_analytics` 13.1 and `firebase_crashlytics` 6.1 are the
versions released with `firebase_core` 5.2 (Flutter BoM 5.2.0). The driver app
now lists `firebase_core`, `firebase_crashlytics`, `firebase_analytics` and
`crypto`; the customer app adds `firebase_analytics`. After pulling, run
`flutter pub get` in `apps/customer` and `apps/driver`, then `pod install` in
each `ios/` folder, and commit the updated `pubspec.lock` and `Podfile.lock`.

The driver Android build now reads `android/app/google-services.json` the same
way the customer build does (no Google services Gradle plugin needed), so the
file copied by `scripts/mobile/firebase-config.sh` starts push, Crashlytics
and Analytics in the driver app too.

## Still to do by hand

1. **Apple push key (iPhone pushes, Live Activities, call rings).** Apple
   Developer > Certificates, IDs & Profiles > Keys > "+" > tick Apple Push
   Notifications service (APNs) > download the `.p8` (only once). Then in
   Firebase, for **both** projects: Project settings > Cloud Messaging > Apple
   app configuration > each iOS app > APNs Authentication Key > upload the
   `.p8` with its Key ID and your Team ID. The same `.p8` also goes on the
   server for Live Activities and calls: `APNS_KEY_PATH`, `APNS_KEY_ID`,
   `APNS_TEAM_ID` (docs/ops/ios-live-activity.md, docs/ops/in-app-calls.md).
2. **Server key for sending pushes (secret, never in git or chat).** Firebase >
   Project settings > Service accounts > Firebase Admin SDK > "Generate new
   private key" (one for production, one for staging). On the server, save it
   as `deploy/secrets/firebase.json` and set
   `FCM_CREDENTIALS=/run/secrets/tastylife/firebase.json` in `deploy/.env`
   (the push service reads `FCM_CREDENTIALS`; there is no
   `FIREBASE_CREDENTIALS`). Readable only by root and the push service; never
   commit it. Step by step, with checks: [push-checklist.md](push-checklist.md).
3. **Limit the keys (do this before launch).** The `api_key` values in
   `apps/firebase/` are meant to ship inside the apps and are not secrets, but
   unrestricted they can be used by anyone, from anywhere, against every
   Google API the project has switched on (quota and bills in your name).
   For each project (tastylife-prod, tastylife-staging), Google Cloud console >
   APIs & Services > Credentials:
   - **Android key** ("Android key (auto created by Firebase)"): Application
     restrictions > Android apps > add `com.tastylife.customer` and
     `com.tastylife.driver`, each with the SHA-256 of the upload key
     (`keytool -list -v -keystore upload.jks`) **and** the SHA-256 of Google
     Play's app signing key (Play Console > the app > Test and release > App
     integrity > App signing): phones installed from Play carry Play's
     signature, not yours.
   - **iOS key** ("iOS key (auto created by Firebase)"): Application
     restrictions > iOS apps > `com.hagobsarkissian.tastylife` (customer) and
     `com.tastylife.driver`.
   - **Both keys**, API restrictions > Restrict key > only what the apps use:
     Firebase Installations API, Firebase Cloud Messaging API (and FCM
     Registration API), Firebase Remote Config API, Firebase Crashlytics API,
     Google Analytics for Firebase / Firebase Analytics, Token Service API.
     Check after a test build that pushes still arrive and crashes still
     appear; add an API back only if a test shows it missing.
   - The **Google Maps key** is separate (docs/demo/google-maps-setup.md):
     restrict it the same way, to Maps SDK for Android / for iOS only.
4. **Android release fingerprint.** Firebase > each Android app > Add
   fingerprint > the SHA-256 of the release key (`keytool -list -v -keystore
   upload.jks`), needed by some Google services.
