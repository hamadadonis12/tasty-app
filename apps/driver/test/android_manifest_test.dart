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

  test('the release manifest asks for what the app uses while a driver works (RM-46)', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    for (final permission in [
      // Offers and delivery news, Android 13 and later.
      'POST_NOTIFICATIONS',
      // Dispatch needs the driver's position while online.
      'ACCESS_FINE_LOCATION',
      'ACCESS_COARSE_LOCATION',
      // Positions keep coming while the driver navigates in another app.
      'FOREGROUND_SERVICE',
      'FOREGROUND_SERVICE_LOCATION',
      'WAKE_LOCK',
    ]) {
      expect(manifest, contains('<uses-permission android:name="android.permission.$permission"/>'), reason: permission);
    }

    // The foreground service covers the background: asking for background
    // location as well would only add a Play review and a scarier prompt.
    expect(manifest, isNot(contains('ACCESS_BACKGROUND_LOCATION')));
    // Photos are taken by the camera app, which needs no permission here;
    // declaring CAMERA without asking for it would make that fail.
    expect(manifest, isNot(contains('android.permission.CAMERA')));
  });

  test('the app is named for drivers, not "driver"', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(manifest, contains('android:label="TastyLife Driver"'));
  });

  test('the login token cannot leave the phone in an Android backup (audit DA-19)', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(manifest, contains('android:allowBackup="false"'));
  });

  test('push registration is switched on for Firebase installation ids', () {
    // The push package calls register()/onRegistered (firebase_messaging 17).
    // Firebase only reports an id that way when this flag is on.
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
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
