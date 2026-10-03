import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The declarations without which "Use my location" fails on a real device.
///
/// A missing Info.plist string does not produce a warning - iOS kills the app
/// the moment it asks for a position, and on a simulator with a mocked
/// location nothing is wrong. That is a bug that only ever appears on a
/// handset, so it is checked here instead.
void main() {
  group('iOS', () {
    test('declares why it wants the location, while in use', () {
      final plist = File('ios/Runner/Info.plist').readAsStringSync();

      expect(
        plist,
        contains('NSLocationWhenInUseUsageDescription'),
        reason: 'iOS terminates the app when it asks for a position without this',
      );

      // And explains it in terms the person reading the dialog can act on.
      expect(plist, contains('deliver'));
    });

    test('does not ask for background location', () {
      final plist = File('ios/Runner/Info.plist').readAsStringSync();

      // The Customer app has no reason to know where somebody is once they
      // have put it down.
      expect(plist, isNot(contains('NSLocationAlwaysAndWhenInUseUsageDescription')));
      expect(plist, isNot(contains('NSLocationAlwaysUsageDescription')));
    });
  });

  group('Android', () {
    test('declares fine and coarse location', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

      expect(manifest, contains('android.permission.ACCESS_FINE_LOCATION'));
      expect(manifest, contains('android.permission.ACCESS_COARSE_LOCATION'));
    });

    test('does not ask for background location or a foreground service', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

      // Checked as a declaration, not as a substring: a comment explaining
      // why the permission is absent would otherwise fail this.
      for (final permission in [
        'android.permission.ACCESS_BACKGROUND_LOCATION',
        'android.permission.FOREGROUND_SERVICE_LOCATION',
      ]) {
        expect(
          manifest,
          isNot(contains('<uses-permission android:name="$permission"')),
          reason: '$permission should not be declared',
        );
      }
    });
  });
}
