# tastylife_calls

In-app calls between a customer and their driver, shared by both apps: over
the internet (WebRTC), never by phone number, free and self-hosted. How it
works, the server side and what to set up: [docs/ops/in-app-calls.md](../../docs/ops/in-app-calls.md).

- `CallController`: the call state machine (ringing, connecting, talking,
  ended and why) that the call screens show. Pure Dart around three
  interfaces, so it is unit-tested with fakes (`test/`).
- `CallApi`: `/calls` endpoints, over each app's own API client.
- `WebRtcCallMedia`: microphone, speaker, connection (flutter_webrtc).
- `CallKitRinger`: system call screens (flutter_callkit_incoming): CallKit on
  iPhones, the full-screen incoming call on Android.

Packages added: `flutter_webrtc` and `flutter_callkit_incoming`. Run
`flutter pub get` here and in both apps (the lock files are not committed
with them yet).
