# Google Maps for the Customer app

The tracking screen can show the restaurant, the delivery address and the
driver on a map. It needs a Google Maps API key, and that key is **not** in
this repository — not in source, not in a committed plist, not in a committed
manifest, and not in CI logs.

A build with no key is not broken. The map renders as
"Map unavailable in this build" and the status timeline beside it stays live,
because every fact on that screen comes from `/api/v1` rather than from the
map.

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

The key goes in `android/local.properties`, which is already ignored by git:

```properties
GOOGLE_MAPS_API_KEY=your-key-here
```

`android/app/build.gradle.kts` reads it and injects it as a manifest
placeholder, so the key never appears in `AndroidManifest.xml` in source. See
`android/local.properties.example`.

## iOS

The key goes in `ios/Flutter/Maps.xcconfig`, which is ignored by git:

```
GOOGLE_MAPS_API_KEY = your-key-here
```

`ios/Runner/Info.plist` references it as `$(GOOGLE_MAPS_API_KEY)` and
`AppDelegate.swift` passes it to `GMSServices`. See
`ios/Flutter/Maps.xcconfig.example`.

## CI

Provide the key as a secret and write the two files during the build. Never
echo it: a secret printed in a log is a secret published.

## Running with a map

```bash
flutter run \
  --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1 \
  --dart-define=GOOGLE_MAPS_CONFIGURED=true
```

## Status

**Unverified.** The abstraction, the marker contract and the fallback are in
place and tested, and the plugin is not yet wired to the native SDKs. The map
must not be described as working until it has rendered on a physical device
with a valid, restricted key.

What the map will and will not do, when it is wired:

- Markers for the pickup, the drop-off and the driver, each from a coordinate
  the backend supplied.
- The camera framed on the markers that exist. No default city view, and no
  invented padding around a single point.
- **No** animated movement between positions, **no** drawn route or polyline,
  and **no** traffic-based arrival time. None of those come from the backend,
  and a map that smooths over missing data is a map that lies about where
  somebody's dinner is.
