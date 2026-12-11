# Extra shrinking rules for the release build. Flutter's Gradle plugin adds this
# file by itself when it exists (next to its own rules and Android's defaults).

# Huawei Push Kit (HMS), for Huawei phones without Google services
# (HuaweiPush.kt). The SDK loads parts of itself by name, so R8 keeps it whole,
# as Huawei's integration guide asks.
-keepattributes *Annotation*,Exceptions,InnerClasses,Signature,SourceFile,LineNumberTable
-keep class com.huawei.hms.** { *; }

# The SDK also refers to Huawei analytics, EMUI system classes and BouncyCastle,
# which only some phones have and which it checks for before use. Without these
# lines R8 stops the release build with "Missing classes detected".
-dontwarn com.huawei.android.os.BuildEx$VERSION
-dontwarn com.huawei.hianalytics.**
-dontwarn com.huawei.libcore.io.**
-dontwarn org.bouncycastle.crypto.**

# In-app calls (docs/ops/in-app-calls.md): the WebRTC engine and the incoming
# call screens are reached from native code by name, which shrinking breaks.
-keep class org.webrtc.** { *; }
-keep class com.cloudwebrtc.webrtc.** { *; }
-keep class com.hiennv.flutter_callkit_incoming.** { *; }
