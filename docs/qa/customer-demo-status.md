# Customer app — demo status

**Frozen at commit `6f366c5` (2026-09-14).**

The customer frontend is **demo-ready**. It is **not production-ready** and
**not Android-ready**. Do not describe it as either.

Driver, Admin, Kitchen OS and backend work is paused and out of scope until
requested.

## What "demo-ready" rests on

| Evidence | Result |
|---|---|
| Customer layout matrix | 450/450 — 320/390/900/1024/1280 px x 1.0/1.3/2.0 text scale |
| Automated suite | 83 passing |
| Compile errors | 0 (`flutter analyze`: 82 warnings/info, none new) |
| iOS Simulator build | succeeds and launches |

The whole journey runs on local, simulated data with no backend: onboarding,
login, browse, customise, cart, checkout, order success, tracking, delivery,
history/reorder, and Reset demo. All restaurant and menu photography is
bundled, so onboarding and the ordering flow render offline.

## Acceptance limitations — still open

These are **not** closed and must not be reported as closed.

### 1. Keyboard behaviour and back navigation need a human walkthrough

Not verified. The simulator here cannot be driven by tap: `simctl` has no tap
command and AppleScript has no assistive access, so no agent-run walkthrough
covered text entry, keyboard insets, dismissal, or the system back gesture
across the journey.

What *is* covered automatically: layout at every supported width and text
scale (the matrix), touch-target sizes at 320px against the 44px minimum
(`touch_targets_test.dart`), and the Settings → Reset → onboarding path on a
single mounted app (`reset_demo_test.dart`).

Needs: a short manual pass on a device or simulator, at minimum through
login → address entry → checkout → back navigation out of each.

### 2. The Android APK has never been built

There is no Android SDK on the development machine — `flutter doctor` reports
the toolchain missing, and neither `sdkmanager` nor `adb` is present. **No APK
has been produced and none has been launched.**

The configuration looks sound but is unverified: `applicationId`
`com.tastylife.customer`; INTERNET, RECORD_AUDIO and POST_NOTIFICATIONS
declared; all 26 restaurant assets registered in `pubspec.yaml`.

Android is ready only once the SDK is installed, `flutter build apk --debug`
succeeds, and the APK is installed and launched on a device or emulator.

## Demo honesty

The build states its own limits on screen, via `lib/widgets/demo_mode.dart`:
login explains any six digits work and that it is not secure; checkout states
no payment is taken; order success states the order exists only on this
device; tracking and the handover PIN are marked simulated. Nothing presents
OTP, payment or delivery verification as production-secure.

Backend blockers: see `backend-blockers.md`.
