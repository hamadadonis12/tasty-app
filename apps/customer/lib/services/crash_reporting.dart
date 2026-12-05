import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_crashlytics/firebase_crashlytics.dart';
import 'package:flutter/foundation.dart';
import 'package:tastylife_push/tastylife_push.dart' show FirebaseSettings;

/// Crash reports to Firebase Crashlytics, from release builds only (RM-42).
///
/// Sentry (CrashReporter, in tastylife_push) keeps reporting when the build
/// has a DSN; Crashlytics adds native crashes and the Play and App Store
/// crash views. It starts only when all of these hold:
///
/// - the build is a release build, so debug runs and tests never report;
/// - the build has the Firebase settings for this platform, the same
///   --dart-define values push uses (FIREBASE_PROJECT_ID and the rest, see
///   docs/ops/mobile-release.md). No google-services.json or
///   GoogleService-Info.plist is needed.
///
/// Collection is off in the Android manifest and the iOS Info.plist, so the
/// native SDK sends nothing until this turns it on. Reports carry the error,
/// the app version, the phone model and system and Crashlytics' random
/// installation id; no user id is set, so nothing names the customer.
class CrashReporting {
  const CrashReporting._();

  /// Turn Crashlytics on when this build may use it; true when it is on.
  /// Never throws: a crash reporter must not be why the app fails to start.
  static Future<bool> start({
    bool release = kReleaseMode,
    FirebaseSettings? settings,
    TargetPlatform? platform,
  }) async {
    if (!release) return false;

    final options = (settings ?? FirebaseSettings.fromEnvironment())
        .optionsFor(platform ?? defaultTargetPlatform);
    if (options == null) return false;

    try {
      if (Firebase.apps.isEmpty) await Firebase.initializeApp(options: options);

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

      return true;
    } catch (_) {
      return false;
    }
  }
}
