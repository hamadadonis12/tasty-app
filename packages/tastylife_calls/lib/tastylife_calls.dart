/// In-app calls between a TastyLife customer and their driver, over the
/// internet, never by phone number (docs/ops/in-app-calls.md).
///
/// - [CallController]: one phone's side of a call, from "Call" to hanging up
///   (the screens listen to it).
/// - [CallApi]: the calls API, over the app's own client ([CallTransport]).
/// - [WebRtcCallMedia]: the sound, phone to phone or through our relay.
/// - [CallKitRinger]: the system's call screens (CallKit, Android's
///   full-screen incoming call), and [showIncomingCallFromPush] for a
///   background push handler.
library;

export 'src/call_api.dart';
export 'src/call_controller.dart';
export 'src/call_media.dart';
export 'src/call_models.dart';
export 'src/call_ringer.dart';
export 'src/call_screen.dart';
export 'src/callkit_ringer.dart';
export 'src/webrtc_call_media.dart';
