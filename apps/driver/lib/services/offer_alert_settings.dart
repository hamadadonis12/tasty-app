import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

/// What could stop a delivery offer from ringing on this phone (RM-47).
@immutable
class OfferAlertStatus {
  const OfferAlertStatus({required this.notifications, required this.fullScreen});

  static const ok = OfferAlertStatus(notifications: true, fullScreen: true);

  /// Notifications are allowed, and the offers channel is not silenced.
  final bool notifications;

  /// An offer may open full screen on a locked phone. Android 14 and later
  /// ask the driver for this once; earlier versions always allow it.
  final bool fullScreen;

  bool get needsAttention => !notifications || !fullScreen;
}

/// Asks Android (MainActivity and OfferAlerts.kt) whether offers can ring
/// and open full screen, and opens the settings page that fixes it.
///
/// Everywhere else - iPhones, where the notification permission is asked at
/// sign-in and offers are time-sensitive alerts, and tests without the
/// native side - everything is reported as fine, so nothing is shown.
class OfferAlertSettings {
  const OfferAlertSettings({MethodChannel channel = const MethodChannel('tastylife/offer_alerts')}) : _channel = channel;

  final MethodChannel _channel;

  Future<OfferAlertStatus> status() async {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return OfferAlertStatus.ok;
    try {
      final answer = await _channel.invokeMapMethod<String, bool>('status');
      return OfferAlertStatus(
        notifications: answer?['notifications'] ?? true,
        fullScreen: answer?['fullScreen'] ?? true,
      );
    } catch (_) {
      return OfferAlertStatus.ok;
    }
  }

  /// True when a settings page opened.
  Future<bool> openSettings() async {
    try {
      return await _channel.invokeMethod<bool>('openSettings') ?? false;
    } catch (_) {
      return false;
    }
  }
}
