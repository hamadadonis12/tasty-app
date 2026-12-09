import 'package:flutter/foundation.dart';
import 'package:url_launcher/url_launcher.dart';

/// Where this app is updated (RM-42).
///
/// Android goes to Google Play by the application id, which never changes
/// after the first upload. The App Store needs the app's number, which Apple
/// gives when the app is created in App Store Connect; it is passed as
/// `--dart-define=APP_STORE_ID=<number>`. Until then an iPhone is told to
/// update from the App Store without a button to take it there.
class StoreLink {
  const StoreLink._();

  static const androidPackage = 'com.tastylife.customer';

  static const appStoreId = String.fromEnvironment('APP_STORE_ID');

  /// Opens a link outside the app. Replaced by tests.
  static Future<bool> Function(Uri) launcher =
      (uri) => launchUrl(uri, mode: LaunchMode.externalApplication);

  /// The store page for [platform] (this phone by default), or null when
  /// there is none to open.
  static Uri? forPlatform([TargetPlatform? platform]) =>
      switch (platform ?? defaultTargetPlatform) {
        TargetPlatform.android =>
          Uri.parse('https://play.google.com/store/apps/details?id=$androidPackage'),
        TargetPlatform.iOS when appStoreId.isNotEmpty =>
          Uri.parse('https://apps.apple.com/app/id$appStoreId'),
        _ => null,
      };

  /// Whether there is a store page to send this phone to.
  static bool get available => forPlatform() != null;

  /// Opens the store page; false when there is none or it would not open.
  static Future<bool> open() async {
    final uri = forPlatform();
    if (uri == null) return false;
    try {
      return await launcher(uri);
    } catch (_) {
      return false;
    }
  }
}
