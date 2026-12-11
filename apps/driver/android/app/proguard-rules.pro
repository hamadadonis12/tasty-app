# Kept whole in release builds (Flutter adds this file to R8's rules).
# In-app calls (docs/ops/in-app-calls.md): the WebRTC engine and the incoming
# call screens are reached from native code by name, which shrinking breaks.
-keep class org.webrtc.** { *; }
-keep class com.cloudwebrtc.webrtc.** { *; }
-keep class com.hiennv.flutter_callkit_incoming.** { *; }
