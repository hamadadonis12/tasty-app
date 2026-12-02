import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The store build reads only the main manifest. The debug and profile
/// manifests add INTERNET for development, which hid that the release build
/// had no network access at all (audit DA-01).
void main() {
  test('the release manifest lets the app reach the network', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(
      manifest,
      contains('<uses-permission android:name="android.permission.INTERNET"/>'),
    );
  });

  test('the app is named for drivers, not "driver"', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(manifest, contains('android:label="TastyLife Driver"'));
  });

  test('the login token cannot leave the phone in an Android backup (audit DA-19)', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(manifest, contains('android:allowBackup="false"'));
  });
}
