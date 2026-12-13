import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The Android build settings behind the staging report's driver build
/// findings (P1, P7, P8). Gradle cannot run in the tests; these keep the
/// settings from quietly going away.
void main() {
  final gradle = File('android/app/build.gradle.kts').readAsStringSync();

  test('native code only for the CPUs Flutter built for, x86_64 by default (P1)', () {
    // Build 11's x86_64 folder had a plugin's libraries but no libflutter.so
    // or libapp.so, so the app would close at once on x86_64 devices.
    expect(gradle, contains('"android-x64" to "x86_64"'));
    expect(gradle, contains('listOf("android-arm", "android-arm64", "android-x64")'));
    expect(gradle, contains('abiFilters.addAll(flutterAbis)'));
    expect(gradle, contains('if (!splitPerAbi)'));
  });

  test('a release is signed with the one upload key, from key.properties or the settings (P7)', () {
    expect(gradle, contains('signingConfigs.getByName("release")'));
    expect(gradle, contains('System.getenv("TASTYLIFE_ANDROID_KEYSTORE")'));
    expect(gradle, contains('a release build would be signed with the public debug key'));
    expect(gradle, contains('is missing \${missing.joinToString()}'));
    expect(gradle, contains('which does not exist'));
  });

  test('the build script raises the version and checks the APK (P1, P7, P8)', () {
    final script = File('../../scripts/mobile/build-android.sh').readAsStringSync();
    expect(script, contains('BUILD_NUMBER=\$(( (\$(date -u +%s) - 1767225600) / 60 ))'));
    expect(script, contains('rev-list --count HEAD'));
    expect(script, contains('--dart-define="APP_VERSION=\$VERSION"'));
    expect(script, contains('CN=Android Debug'));
    expect(script, contains('libflutter.so libapp.so'));
    expect(script, isNot(contains('-PallowDebugSigning')));
  });
}
