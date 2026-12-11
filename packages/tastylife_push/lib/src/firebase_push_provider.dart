import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';

import 'push_provider.dart';

/// Firebase settings for this build, from --dart-define values.
///
/// Taken from the Firebase console (Project settings > Your apps), one app
/// per store build. Nothing is committed: a build without them simply has no
/// push - unless it was given the platform's own Firebase files instead
/// (google-services.json, GoogleService-Info.plist; see [start] and
/// docs/ops/mobile-release.md).
///
///   FIREBASE_PROJECT_ID, FIREBASE_MESSAGING_SENDER_ID,
///   FIREBASE_ANDROID_API_KEY, FIREBASE_ANDROID_APP_ID,
///   FIREBASE_IOS_API_KEY, FIREBASE_IOS_APP_ID, FIREBASE_IOS_BUNDLE_ID
class FirebaseSettings {
  const FirebaseSettings({
    required this.projectId,
    required this.messagingSenderId,
    required this.androidApiKey,
    required this.androidAppId,
    required this.iosApiKey,
    required this.iosAppId,
    required this.iosBundleId,
  });

  factory FirebaseSettings.fromEnvironment() => const FirebaseSettings(
        projectId: String.fromEnvironment('FIREBASE_PROJECT_ID'),
        messagingSenderId: String.fromEnvironment('FIREBASE_MESSAGING_SENDER_ID'),
        androidApiKey: String.fromEnvironment('FIREBASE_ANDROID_API_KEY'),
        androidAppId: String.fromEnvironment('FIREBASE_ANDROID_APP_ID'),
        iosApiKey: String.fromEnvironment('FIREBASE_IOS_API_KEY'),
        iosAppId: String.fromEnvironment('FIREBASE_IOS_APP_ID'),
        iosBundleId: String.fromEnvironment('FIREBASE_IOS_BUNDLE_ID'),
      );

  final String projectId;
  final String messagingSenderId;
  final String androidApiKey;
  final String androidAppId;
  final String iosApiKey;
  final String iosAppId;
  final String iosBundleId;

  /// Start Firebase for this build (QA TL-023), and say whether it runs.
  ///
  /// With the --dart-define settings when the build has them; otherwise
  /// from the platform's own files, when the build was given them:
  /// android/app/google-services.json (read by android/app/build.gradle.kts)
  /// or GoogleService-Info.plist in the Xcode project. Never throws: a
  /// build with neither runs on without push or crash reports.
  Future<bool> start({TargetPlatform? platform}) async {
    if (kIsWeb) return false;
    final target = platform ?? defaultTargetPlatform;
    final options = optionsFor(target);
    final hasNativeFiles = target == TargetPlatform.android || target == TargetPlatform.iOS;
    if (options == null && !hasNativeFiles) return false;

    try {
      if (Firebase.apps.isNotEmpty) return true;
      if (options != null) {
        await Firebase.initializeApp(options: options);
      } else {
        // The default app from the platform's own Firebase files; throws
        // when the build has none.
        await Firebase.initializeApp();
      }
      return true;
    } catch (e) {
      debugPrint('Firebase could not start; push is off: $e');
      return false;
    }
  }

  /// The options for this platform, or null when this build has none.
  FirebaseOptions? optionsFor(TargetPlatform platform) {
    if (projectId.isEmpty || messagingSenderId.isEmpty) return null;

    switch (platform) {
      case TargetPlatform.android:
        if (androidApiKey.isEmpty || androidAppId.isEmpty) return null;
        return FirebaseOptions(
          apiKey: androidApiKey,
          appId: androidAppId,
          messagingSenderId: messagingSenderId,
          projectId: projectId,
        );
      case TargetPlatform.iOS:
        if (iosApiKey.isEmpty || iosAppId.isEmpty) return null;
        return FirebaseOptions(
          apiKey: iosApiKey,
          appId: iosAppId,
          messagingSenderId: messagingSenderId,
          projectId: projectId,
          iosBundleId: iosBundleId.isEmpty ? null : iosBundleId,
        );
      default:
        return null;
    }
  }
}

/// Push through Firebase Cloud Messaging: iPhones (through Apple's service,
/// set up in the Firebase project) and Android phones with Google services.
class FirebasePushProvider implements PushProvider {
  FirebasePushProvider._(this._messaging);

  final FirebaseMessaging _messaging;

  /// Starts Firebase with this build's settings; null when the build has
  /// none or Firebase cannot start, so the app runs on without push.
  static Future<FirebasePushProvider?> start(FirebaseSettings settings) async {
    if (!await settings.start()) return null;

    try {
      final messaging = FirebaseMessaging.instance;
      // iPhones: show notifications that arrive while the app is open too.
      await messaging.setForegroundNotificationPresentationOptions(alert: true, badge: true, sound: true);
      return FirebasePushProvider._(messaging);
    } catch (e) {
      debugPrint('Firebase could not start; push is off: $e');
      return null;
    }
  }

  /// Run [handler] for messages that arrive while the app is in the
  /// background or closed (Android). [handler] must be a top-level function
  /// marked `@pragma('vm:entry-point')`: it runs in a separate isolate, with
  /// plugins but none of the app's state. Safe to call when Firebase is not
  /// set up: then nothing is registered.
  static void onBackgroundMessage(Future<void> Function(RemoteMessage message) handler) {
    if (kIsWeb) return;
    try {
      FirebaseMessaging.onBackgroundMessage(handler);
    } catch (e) {
      debugPrint('Firebase background messages unavailable: $e');
    }
  }

  @override
  String? get service => 'fcm';

  @override
  Future<bool> requestPermission() async {
    try {
      final settings = await _messaging.requestPermission(alert: true, badge: true, sound: true);
      return settings.authorizationStatus == AuthorizationStatus.authorized ||
          settings.authorizationStatus == AuthorizationStatus.provisional;
    } catch (e) {
      debugPrint('Notification permission request failed: $e');
      return false;
    }
  }

  @override
  Future<String?> token() async {
    try {
      if (defaultTargetPlatform == TargetPlatform.iOS) {
        // Firebase needs Apple's token first; it can take a moment after
        // permission is granted.
        for (var i = 0; i < 5 && await _messaging.getAPNSToken() == null; i++) {
          await Future<void>.delayed(const Duration(seconds: 1));
        }
      }
      // The token arrives on onRegistered once registration completes;
      // listen first so it cannot be missed.
      final registered = _messaging.onRegistered.first;
      await _messaging.register();
      final token = await registered.timeout(const Duration(seconds: 15));
      return token.isEmpty ? null : token;
    } catch (e) {
      debugPrint('Firebase token unavailable: $e');
      return null;
    }
  }

  /// Firebase reports each registration, including a replaced token.
  @override
  Stream<String> get tokenRefreshes => _messaging.onRegistered;

  @override
  Stream<PushNotice> get notices => FirebaseMessaging.onMessage.map(_notice);

  @override
  Stream<PushNotice> get opened async* {
    final initial = await _messaging.getInitialMessage();
    if (initial != null) yield _notice(initial);
    yield* FirebaseMessaging.onMessageOpenedApp.map(_notice);
  }

  static PushNotice _notice(RemoteMessage message) => PushNotice(
        title: message.notification?.title,
        body: message.notification?.body,
        data: message.data.map((key, value) => MapEntry(key, '$value')),
      );
}
