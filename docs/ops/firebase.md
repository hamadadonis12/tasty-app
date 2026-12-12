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
   as `deploy/secrets/firebase-service-account.json` (or the path set in
   `FIREBASE_CREDENTIALS` for the push service), readable only by the push
   service, encrypted with SOPS like the other secrets. Never commit it.
3. **Limit the keys (recommended).** Google Cloud console > APIs & Services >
   Credentials: for the Android key add the two package names and the release
   SHA-256 fingerprint; for the iOS key add the two bundle IDs.
4. **Android release fingerprint.** Firebase > each Android app > Add
   fingerprint > the SHA-256 of the release key (`keytool -list -v -keystore
   upload.jks`), needed by some Google services.
