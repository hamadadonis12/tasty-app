import 'dart:io';

import 'package:customer/services/crash_reporting.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_push/tastylife_push.dart' show FirebaseSettings;

/// Crashlytics reports from release builds only, and only with Firebase
/// settings (RM-42). Debug runs and tests never report.
void main() {
  const settings = FirebaseSettings(
    projectId: 'tastylife-test',
    messagingSenderId: '123',
    androidApiKey: 'test-key',
    androidAppId: '1:123:android:abc',
    iosApiKey: '',
    iosAppId: '',
    iosBundleId: '',
  );

  test('stays off in a debug build and in tests', () async {
    final before = FlutterError.onError;

    expect(await CrashReporting.start(settings: settings, platform: TargetPlatform.android), isFalse);
    expect(FlutterError.onError, same(before));
  });

  test('stays off in a release build without Firebase settings', () async {
    final before = FlutterError.onError;

    // These tests are built without any FIREBASE_* define.
    expect(await CrashReporting.start(release: true), isFalse);
    expect(await CrashReporting.start(release: true, settings: settings, platform: TargetPlatform.iOS), isFalse);
    expect(FlutterError.onError, same(before));
  });

  group('the native SDKs wait to be turned on', () {
    test('Android: collection off, and no build id required', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      expect(
        manifest,
        matches(RegExp(r'android:name="firebase_crashlytics_collection_enabled"\s+android:value="false"')),
      );

      final resources = File('android/app/src/main/res/values/crashlytics.xml').readAsStringSync();
      expect(resources, contains('<bool name="com.crashlytics.RequireBuildId">false</bool>'));
    });

    test('iPhone: collection off', () {
      final plist = File('ios/Runner/Info.plist').readAsStringSync();
      expect(plist, matches(RegExp(r'<key>FirebaseCrashlyticsCollectionEnabled</key>\s*<false/>')));
    });
  });
}
