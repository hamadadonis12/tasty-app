# Google Maps for the Customer app

The tracking screen can show the restaurant, the delivery address and the
driver on a map. It needs a Google Maps API key, and that key is **not** in
this repository — not in source, not in a committed plist, not in a committed
manifest, and not in CI logs.

A build with no key still shows a map: the tracking screen falls back to
OpenStreetMap tiles (`flutter_map`), which need no key, with the same
restaurant, address and driver pins and the same dashed line. A store build
should still be given a Google key, because OpenStreetMap's public tile
servers are meant for light use. `--dart-define=KEY_FREE_MAP=false` turns the
fallback off; the places are then listed as words.

## What the app needs

Two separate things, and both are required for a map to appear:

1. **The native key**, read by the Maps SDK on each platform.
2. **`--dart-define=GOOGLE_MAPS_CONFIGURED=true`**, which is how the Dart side
   knows to render a map instead of the fallback. Without it the app shows the
   fallback even if a native key is present — deliberately, so that a build
   which has not been told it has a key never renders the grey rectangle with a
   watermark that a keyless Maps widget produces. That rectangle looks like a
   bug, and people file it as one.

## Getting a key

1. In the Google Cloud console, create or choose a project.
2. Enable **Maps SDK for Android** and **Maps SDK for iOS**.
3. Create an API key.
4. Restrict it before using it anywhere:
   - Android: restrict to the app's package name and signing certificate
     SHA-1.
   - iOS: restrict to the bundle identifier.
   - Restrict the key to the two Maps SDKs and nothing else.

An unrestricted key is a billable resource anyone who extracts it from an APK
can spend.

## Android

The key goes in `android/local.properties`, which git already ignores:

```properties
GOOGLE_MAPS_API_KEY=your-key-here
```

`android/app/build.gradle.kts` reads that file (falling back to a
`GOOGLE_MAPS_API_KEY` environment variable, for CI) and injects the value as
the `googleMapsApiKey` manifest placeholder. `AndroidManifest.xml` references
it as `${googleMapsApiKey}` in the `com.google.android.geo.API_KEY`
meta-data, so the key never appears in source. With no key the placeholder is
empty, the app renders its fallback, and the build still works.

Passing `-PrequireGoogleMaps` makes a missing key fail the build instead —
for a release that is supposed to have one. Without that flag a keyless build
is a supported configuration, not an error.

The key can also travel in the build's settings file
(`--dart-define-from-file=config/staging.json` with `GOOGLE_MAPS_API_KEY`,
QA TL-016): Gradle reads it from there, and the Dart side then knows a key
is present without `GOOGLE_MAPS_CONFIGURED`. Order of precedence:
`local.properties`, the `GOOGLE_MAPS_API_KEY` environment variable, the
settings file.

See `android/local.properties.example`.

## iOS

The key goes in `ios/Flutter/Maps.xcconfig`, which git ignores:

```
GOOGLE_MAPS_API_KEY = your-key-here
```

`ios/Flutter/Debug.xcconfig` and `Release.xcconfig` pull it in with
`#include?` — the optional form, so a checkout without the file still builds.
The Runner target uses Debug.xcconfig for Debug and Release.xcconfig for both
Profile and Release, so all three configurations are covered.

`ios/Runner/Info.plist` exposes it to the native target as `GoogleMapsApiKey`
(`$(GOOGLE_MAPS_API_KEY)`), and `AppDelegate.swift` calls
`GMSServices.provideAPIKey` **only** when the value is present and was
actually substituted. Calling it with an empty string makes the SDK complain
on every launch, so a keyless build simply does not call it.

See `ios/Flutter/Maps.xcconfig.example`.

## CI

Provide the key as a secret and write the two files during the build. Never
echo it: a secret printed in a log is a secret published.

## Running with a map

```bash
flutter run \
  --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1 \
  --dart-define=GOOGLE_MAPS_CONFIGURED=true
```

## What the map does

- A marker each for the pickup, the drop-off and the driver, from coordinates
  the backend supplied. Three distinct hues, and each carries its role
  ("Restaurant", "Your address", "Your driver") as well as its name, so a
  tapped marker and a screen reader both say which is which.
- The camera frames the markers that exist. One marker centres on itself
  rather than being asked to frame a zero-size box; no markers means no
  camera move at all, because there is nowhere honest to point.
- The camera re-frames only when a real position changes, so it does not
  twitch on every rebuild.
- **No** drawn route or polyline: that would be a guess about which streets a
  driver will take, and there is no routing provider to ask.
- **No** traffic-based arrival time, and **no** animation between invented
  positions — only between ones the backend confirmed.

## Status

**Wired, not verified.** The plugin is added, the Dart side renders a real
`GoogleMap`, and the native configuration above is implemented on both
platforms. No key has been used: nothing here has rendered Google's tiles.

The map must not be described as working until it has rendered on a device or
simulator with a valid, restricted key. Until then every build shows the
fallback, which is a supported state rather than a failure.
