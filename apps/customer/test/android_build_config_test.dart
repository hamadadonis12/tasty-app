import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// The Android build settings behind the outside tester's build findings
/// (QA TL-013, TL-016, TL-022, TL-023). Gradle cannot run here; these keep
/// the settings from quietly going away.
void main() {
  final gradle = File('android/app/build.gradle.kts').readAsStringSync();

  test('native code only for the CPUs Flutter built for, x86_64 by default (TL-013)', () {
    expect(gradle, contains('"android-x64" to "x86_64"'));
    expect(gradle, contains('listOf("android-arm", "android-arm64", "android-x64")'));
    expect(gradle, contains('abiFilters.addAll(flutterAbis)'));
    // Not combined with --split-per-abi, which Gradle refuses.
    expect(gradle, contains('if (!splitPerAbi)'));
  });

  test('a release is signed with the upload key or stops with a plain reason (TL-022, staging P7)', () {
    expect(gradle, contains('signingConfigs.getByName("release")'));
    expect(gradle, contains('a release build would be signed with the public debug key'));
    expect(gradle, contains('is missing \${missing.joinToString()}'));
    expect(gradle, contains('which does not exist'));
    // The same key from the settings when there is no key.properties (P7).
    expect(gradle, contains('System.getenv("TASTYLIFE_ANDROID_KEYSTORE")'));
  });

  test('a release build stops without the Firebase settings of its environment (staging QA P13)', () {
    expect(gradle, contains('val firebaseProblem: String?'));
    expect(gradle, contains('"staging" to "tastylife-staging", "production" to "tastylife-prod"'));
    expect(gradle, contains('-PallowNoFirebase'));
  });

  test('Firebase can come from google-services.json, which is never committed (TL-023)', () {
    expect(gradle, contains('project.file("google-services.json")'));
    expect(gradle, contains('"google_app_id" to it'));
    expect(gradle, contains('resValues = true'));
    expect(File('android/.gitignore').readAsStringSync(), contains('app/google-services.json'));
    expect(File('ios/.gitignore').readAsStringSync(), contains('Runner/GoogleService-Info.plist'));
    // A developer machine may keep a local copy to run the app. It must
    // still stay out of git.
    final tracked = Process.runSync('git', ['ls-files', '--', 'android/app/google-services.json']);
    expect((tracked.stdout as String).trim(), isEmpty);
  });

  test('the Maps key comes from local.properties, the environment or the settings file (TL-016)', () {
    expect(gradle, contains('localProperties.getProperty("GOOGLE_MAPS_API_KEY")'));
    expect(gradle, contains('System.getenv("GOOGLE_MAPS_API_KEY")'));
    expect(gradle, contains('dartDefines["GOOGLE_MAPS_API_KEY"]'));
    expect(gradle, contains('requireGoogleMaps'));
    expect(File('android/app/src/main/AndroidManifest.xml').readAsStringSync(), contains(r'${googleMapsApiKey}'));
  });

  test('build settings files stay out of git, except the example', () {
    final ignore = File('.gitignore').readAsStringSync();
    expect(ignore, contains('/config/*.json'));
    expect(ignore, contains('!/config/example.json'));
    expect(File('config/example.json').readAsStringSync(), contains('"GOOGLE_MAPS_API_KEY": ""'));
  });
}
