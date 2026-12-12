import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:firebase_crashlytics/firebase_crashlytics.dart';
import 'package:flutter/foundation.dart';
import 'package:tastylife_push/tastylife_push.dart' show CrashReporter, FirebaseSettings;

/// Crash reports to Firebase Crashlytics, from release builds only
/// (close-out B3), as in the customer app.
///
/// Sentry (CrashReporter, in tastylife_push) keeps reporting when the build
/// has a SENTRY_DSN; Crashlytics adds native crashes and the Play and App
/// Store crash views. Crashlytics starts only when all of these hold:
///
/// - the build is a release build, so debug runs and tests never report;
/// - the build has the Firebase settings for this platform: the
///   --dart-define values push uses (FIREBASE_PROJECT_ID and the rest), or
///   android/app/google-services.json / ios/Runner/GoogleService-Info.plist
///   (scripts/mobile/firebase-config.sh, docs/ops/firebase.md).
///
/// Collection is off in the Android manifest and the iOS Info.plist, so the
/// native SDK sends nothing until this turns it on.
///
/// Reports carry the error, the app version, the phone model and system,
/// and, once signed in, a code made from the driver's id ([pseudonymousId]):
/// the team can tell that several crashes hit the same driver, and look the
/// driver up in our own database if needed, but the report itself shows no
/// id, name or phone number.
class CrashReporting {
  const CrashReporting._();

  static FirebaseCrashlytics? _crashlytics;

  /// Turn Crashlytics on when this build may use it; true when it is on.
  /// Never throws: a crash reporter must not be why the app fails to start.
  static Future<bool> start({
    bool release = kReleaseMode,
    FirebaseSettings? settings,
    TargetPlatform? platform,
  }) async {
    if (!release) return false;
    if (!await (settings ?? FirebaseSettings.fromEnvironment()).start(platform: platform)) return false;

    try {
      final crashlytics = FirebaseCrashlytics.instance;
      await crashlytics.setCrashlyticsCollectionEnabled(true);

      // Chained after the handlers already installed (Sentry's), which still
      // run and print.
      final previousFlutter = FlutterError.onError;
      FlutterError.onError = (details) {
        previousFlutter?.call(details);
        unawaited(crashlytics.recordError(
          details.exception,
          details.stack,
          reason: details.context,
          fatal: !details.silent,
          printDetails: false,
        ));
      };

      final previousPlatform = PlatformDispatcher.instance.onError;
      PlatformDispatcher.instance.onError = (error, stack) {
        unawaited(crashlytics.recordError(error, stack, fatal: true, printDetails: false));
        return previousPlatform?.call(error, stack) ?? false;
      };

      _crashlytics = crashlytics;
      return true;
    } catch (_) {
      return false;
    }
  }

  /// An error that escaped everything else, caught by the zone main.dart
  /// runs the app in: sent to Crashlytics and Sentry when they are on, and
  /// printed in debug runs. Never throws.
  static void recordZoneError(Object error, StackTrace stack) {
    // Shown in the console of a debug run, as an uncaught error would be.
    if (kDebugMode) FlutterError.presentError(FlutterErrorDetails(exception: error, stack: stack, library: 'driver app'));
    try {
      final crashlytics = _crashlytics;
      if (crashlytics != null) unawaited(crashlytics.recordError(error, stack, fatal: true, printDetails: false));
      final sentry = CrashReporter.active;
      if (sentry != null) unawaited(sentry.capture(error, stack, fatal: true));
    } catch (_) {
      // Nothing more can be done with it.
    }
  }

  /// Tie later reports to this driver, by [pseudonymousId]; null when signed
  /// out. Does nothing while Crashlytics is off.
  static Future<void> setDriver(String? driverId) async {
    final crashlytics = _crashlytics;
    if (crashlytics == null) return;
    try {
      await crashlytics.setUserIdentifier(driverId == null || driverId.isEmpty ? '' : pseudonymousId(driverId));
    } catch (_) {
      // A report without the code is still a report.
    }
  }

  /// A code made from the driver's id: always the same for the same driver,
  /// but the id cannot be read back from it without our own list of ids.
  /// Used for crash reports and analytics instead of the id itself.
  static String pseudonymousId(String driverId) =>
      sha256.convert(utf8.encode('tastylife-driver:$driverId')).toString().substring(0, 32);
}
