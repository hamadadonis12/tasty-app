import 'dart:ui' show Color;

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import '../l10n/tr.dart';
import 'live_order_card.dart';
import 'order_widget.dart';

/// Lock-screen / notification-shade tracking for the in-flight order.
///
/// Mirrors the reference design the client signed off on: restaurant name,
/// a stage headline, the ETA window, an on-time badge, a progress bar and
/// the driver's name + vehicle + plate, with a "Track order" action that
/// reopens the app on the tracker.
///
/// **Driven by the real order (CA-10).** [LiveOrderCard] calls [update]
/// whenever the app learns something about the order - the tracking screen's
/// checks, a live update (G-20), a push while the app is open - and [clear]
/// once it is delivered or cancelled. Nothing here is guessed: no driver, no
/// estimate and no "on time" unless the server said so.
///
///  * **Android**: an ongoing, public notification in the same layout as
///    the iPhone Live Activity and the home screen widget (restaurant and
///    TastyLife logo, sentence, arrival window with "On time", three-part
///    bar, driver and "Track order"), drawn by the app's own Android code
///    (OrderCardViews.kt, channel `tastylife/order_card`) because the plugin
///    cannot draw a custom layout. While the app is closed the order push
///    redraws it (OrderPushReceiver.kt). Where the custom card cannot be
///    shown, the plugin's plain one below is used.
///  * **iOS** shows a lock-screen banner per stage here. The rich, always-on
///    card in the reference screenshot is a **Live Activity**, which needs a
///    native ActivityKit widget extension plus an APNs push token — the phone
///    must be told to redraw while locked, and a local notification cannot do
///    that. [update] is the seam that will drive it; see
///    `docs/live-order-notification.md`.
class LiveOrderNotification implements LiveOrderSurface {
  LiveOrderNotification._();
  static final LiveOrderNotification instance = LiveOrderNotification._();

  static const _channelId = 'live_order_tracking';
  static String get _channelName => tr('Live order tracking');
  static String get _channelDescription =>
      tr('Shows your order progress on the lock screen until it is delivered.');

  /// Fixed id so every stage update *replaces* the same notification instead
  /// of stacking a new one per stage.
  static const int notificationId = 7001;

  final FlutterLocalNotificationsPlugin _plugin =
      FlutterLocalNotificationsPlugin();

  bool _ready = false;
  bool _permitted = false;

  /// The app's own Android card (OrderCardViews.kt).
  static const MethodChannel _nativeCard = MethodChannel('tastylife/order_card');

  /// Payload handed to the tap handler so the app can deep-link to the
  /// tracker. Read by `main.dart`.
  static const String trackPayload = 'track-order';

  /// Initialise channels and ask for permission. Safe to call more than once.
  /// [onTap] fires when the customer taps the notification or its
  /// "Track order" action.
  Future<void> init({void Function(String? payload)? onTap}) async {
    if (_ready) return;

    // Desktop/web have no notification surface we target; skip cleanly so the
    // gallery build keeps running.
    if (!(defaultTargetPlatform == TargetPlatform.android ||
        defaultTargetPlatform == TargetPlatform.iOS)) {
      _ready = true;
      return;
    }

    const settings = InitializationSettings(
      android: AndroidInitializationSettings('@mipmap/ic_launcher'),
      iOS: DarwinInitializationSettings(
        // Asked for explicitly in [_requestPermissions] instead, so the prompt
        // appears when the customer places an order rather than at cold start.
        requestAlertPermission: false,
        requestBadgePermission: false,
        requestSoundPermission: false,
      ),
    );

    try {
      await _plugin.initialize(
        settings: settings,
        onDidReceiveNotificationResponse: (response) =>
            onTap?.call(response.payload),
      );

      final android = _plugin.resolvePlatformSpecificImplementation<
          AndroidFlutterLocalNotificationsPlugin>();
      await android?.createNotificationChannel(
        AndroidNotificationChannel(
          _channelId,
          _channelName,
          description: _channelDescription,
          importance: Importance.high,
          // The shade updates constantly as the driver moves; a sound on each
          // refresh would be unbearable. Stage changes still buzz once via the
          // separate alert path below.
          playSound: false,
        ),
      );
      _ready = true;
    } catch (e) {
      // A missing channel or a denied init must never take down checkout.
      debugPrint('LiveOrderNotification.init failed: $e');
      _ready = true;
    }
  }

  /// Set up for a push handled while the app is closed (Android,
  /// customerBackgroundMessage). Nobody is there to ask for permission: the
  /// card is shown if the phone allows it, and dropped by the phone if not.
  Future<void> initInBackground() async {
    await init();
    _permitted = true;
  }

  /// Ask the OS for permission. Called when an order is placed so the prompt
  /// has obvious context; asking again once the person has answered shows
  /// nothing and returns their answer.
  @override
  Future<bool> requestPermission() async {
    if (!_ready) return false;
    if (_permitted) return true;
    try {
      if (defaultTargetPlatform == TargetPlatform.android) {
        final android = _plugin.resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin>();
        _permitted = await android?.requestNotificationsPermission() ?? false;
      } else if (defaultTargetPlatform == TargetPlatform.iOS) {
        final ios = _plugin.resolvePlatformSpecificImplementation<
            IOSFlutterLocalNotificationsPlugin>();
        _permitted = await ios?.requestPermissions(
              alert: true,
              badge: true,
              sound: true,
            ) ??
            false;
      }
    } catch (e) {
      debugPrint('LiveOrderNotification.requestPermission failed: $e');
      _permitted = false;
    }
    return _permitted;
  }

  /// Create or refresh the live card.
  ///
  /// [progress] is 0..1 across the whole journey. [alert] should be true only
  /// on a stage *transition* — it lets the notification buzz once and, on iOS,
  /// re-present on the lock screen. Continuous progress ticks pass false so
  /// the card updates silently.
  ///
  /// Empty texts and a null [onTime] are left out rather than shown blank:
  /// there is no estimate or driver until the server gives one.
  @override
  Future<void> update({
    required String restaurantName,
    required String headline,
    required String etaWindow,
    required String driverName,
    required String driverVehicle,
    required double progress,
    required bool? onTime,
    bool alert = false,
    LiveOrderCardContent? content,
  }) async {
    if (!_ready || !_permitted) return;

    // Android: the card's own layout, when the open app can draw it.
    if (content != null && defaultTargetPlatform == TargetPlatform.android && await _showNative(content, alert)) {
      return;
    }

    final pct = (progress.clamp(0.0, 1.0) * 100).round();
    final status = onTime == null ? '' : (onTime ? tr('On time') : tr('Running late'));
    final body = [
      [etaWindow, status].where((part) => part.isNotEmpty).join(' · '),
      [driverName, driverVehicle].where((part) => part.isNotEmpty).join(' · '),
    ].where((line) => line.isNotEmpty).join('\n');

    final androidDetails = AndroidNotificationDetails(
      _channelId,
      _channelName,
      channelDescription: _channelDescription,
      importance: Importance.high,
      priority: Priority.high,
      // Keeps the card pinned at the top of the shade and on the lock screen
      // for the life of the delivery, and stops a stray swipe dismissing it.
      ongoing: true,
      autoCancel: false,
      onlyAlertOnce: !alert,
      playSound: alert,
      // Lock-screen content must be fully visible — this is the whole point.
      visibility: NotificationVisibility.public,
      category: AndroidNotificationCategory.progress,
      showProgress: true,
      maxProgress: 100,
      progress: pct,
      color: const Color(0xFFFF9930), // Tasty Life orange
      colorized: false,
      subText: restaurantName,
      styleInformation: BigTextStyleInformation(
        body,
        contentTitle: headline,
        summaryText: restaurantName,
      ),
      actions: <AndroidNotificationAction>[
        AndroidNotificationAction(
          trackPayload,
          tr('Track order'),
          showsUserInterface: true,
          cancelNotification: false,
        ),
      ],
    );

    final iosDetails = DarwinNotificationDetails(
      presentAlert: alert,
      presentBanner: alert,
      presentSound: alert,
      presentList: true,
      subtitle: restaurantName,
      threadIdentifier: _channelId,
      interruptionLevel: InterruptionLevel.timeSensitive,
    );

    try {
      await _plugin.show(
        id: notificationId,
        title: headline,
        body: body,
        notificationDetails:
            NotificationDetails(android: androidDetails, iOS: iosDetails),
        payload: trackPayload,
      );
    } catch (e) {
      debugPrint('LiveOrderNotification.update failed: $e');
    }
  }

  /// Draws [content] in the card's layout (Android). False where it cannot:
  /// no native side (a closed app's background run, a test) or the phone
  /// refused; the plain notification is shown instead.
  Future<bool> _showNative(LiveOrderCardContent content, bool alert) async {
    try {
      return await _nativeCard.invokeMethod<bool>('show', {
            ...OrderWidgetMirror.payloadFor(content),
            'alert': alert,
          }) ??
          false;
    } on MissingPluginException {
      return false;
    } on PlatformException catch (e) {
      debugPrint('LiveOrderNotification native card failed: ${e.code}');
      return false;
    }
  }

  /// Remove the card — the order was delivered or cancelled.
  @override
  Future<void> clear() async {
    if (!_ready) return;
    try {
      await _plugin.cancel(id: notificationId);
    } catch (e) {
      debugPrint('LiveOrderNotification.clear failed: $e');
    }
  }
}
