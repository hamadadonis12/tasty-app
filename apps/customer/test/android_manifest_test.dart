import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// What the store build's manifest promises (audits CA-36, NF-099).
void main() {
  final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

  test('the login token cannot leave the phone in an Android backup', () {
    expect(manifest, contains('android:allowBackup="false"'));
  });

  test('the graphics renderer is a deliberate choice, not left to chance (staging QA P2)', () {
    // Impeller, with Flutter's own fallback to OpenGL on old or faulty GPUs.
    // Changing it is a decision for docs/ops/mobile-release.md, "Graphics on
    // low-end phones", not a side effect.
    expect(manifest, contains('android:name="io.flutter.embedding.android.EnableImpeller"'));
    expect(
      RegExp(r'io\.flutter\.embedding\.android\.EnableImpeller"\s*android:value="true"').hasMatch(manifest),
      isTrue,
      reason: 'see docs/ops/mobile-release.md before switching to Skia',
    );
  });

  test('the app stays upright: its screens are not built for landscape', () {
    expect(manifest, contains('android:screenOrientation="portrait"'));
  });

  test('push registration is switched on for Firebase installation ids', () {
    // The push package calls register()/onRegistered (firebase_messaging 17).
    // Firebase only reports an id that way when this flag is on.
    expect(
      RegExp(r'firebase_messaging_installation_id_enabled"\s*android:value="true"').hasMatch(manifest),
      isTrue,
    );
    final plist = File('ios/Runner/Info.plist').readAsStringSync();
    expect(
      RegExp(r'<key>FirebaseMessagingInstallationIdEnabled</key>\s*<true/>').hasMatch(plist),
      isTrue,
    );
  });
}
