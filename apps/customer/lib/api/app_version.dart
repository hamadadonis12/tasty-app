import 'package:flutter/foundation.dart';
import 'package:package_info_plus/package_info_plus.dart';

/// This build's version, as the phone knows it (QA TL-026).
///
/// Read from the installed package at start-up (AppVersion.load): Android's
/// versionName and versionCode, iOS's CFBundleShortVersionString and
/// CFBundleVersion - whatever `flutter build --build-name/--build-number`
/// wrote. The app used to show a version typed into the source (1.0.0)
/// while Android said 1.1.0 (11).
///
/// Until it is read, and in tests, the version is
/// --dart-define=APP_VERSION, or pubspec.yaml's (kept equal by
/// test/app_version_test.dart).
class AppVersion {
  AppVersion._();

  static const builtVersion = String.fromEnvironment('APP_VERSION', defaultValue: '1.0.0');

  static String _version = builtVersion;
  static String _build = '';

  /// "1.1.0": sent to the server's "is this version still served?" check
  /// (audit G-116) and in crash reports.
  static String get version => _version;

  /// "11", or empty when not known.
  static String get build => _build;

  /// "1.1.0 (11)", for Settings and the licences page: what support asks
  /// for, the same as Android's app info.
  static String get label => _build.isEmpty ? _version : '$_version ($_build)';

  /// Read the installed package's version. Never throws: a phone that
  /// cannot say keeps the built-in one.
  static Future<void> load() async {
    try {
      final info = await PackageInfo.fromPlatform();
      if (info.version.isNotEmpty) _version = info.version;
      _build = info.buildNumber;
    } catch (_) {
      // Keep the built-in version.
    }
  }

  @visibleForTesting
  static void debugSet({required String version, String build = ''}) {
    _version = version;
    _build = build;
  }
}

/// The version, for callers that only need the number.
String get appVersion => AppVersion.version;
