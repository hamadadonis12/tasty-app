import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import 'live_order_card.dart';

/// The home screen widgets: the current order on Android
/// (OrderWidgetProvider.kt) and on the iPhone (ios/OrderWidgets), or "No
/// active order" with a button to order.
///
/// The app writes what they show through the "tastylife/order_widget"
/// channel - MainActivity.kt keeps it in the app's preferences on Android,
/// LiveActivityBridge.swift in the App Group the iPhone widget reads - and
/// the widgets redraw:
///
///   update {orderId, reference, restaurant, headline, status, progress,
///           etaEpoch, driverName, labels}
///   clear {labels}
///
/// `labels` are the widget's own words in the app's language ("No active
/// order", "Order", "Arriving around"), so the native side needs no
/// translations of its own. On Android a closed app's widget is also brought
/// up to date by the order push itself (OrderPushReceiver.kt).
class OrderWidgetMirror implements LiveOrderMirror {
  OrderWidgetMirror({MethodChannel? channel, bool Function()? supported})
      : _channel = channel ?? const MethodChannel(channelName),
        _supported = supported ??
            (() => !kIsWeb &&
                (defaultTargetPlatform == TargetPlatform.iOS || defaultTargetPlatform == TargetPlatform.android));

  static const channelName = 'tastylife/order_widget';

  final MethodChannel _channel;
  final bool Function() _supported;

  /// The widget's own words, in the app's language.
  static Map<String, String> labels() => {
        'noOrder': tr('No active order'),
        'order': tr('Order'),
        'arriving': tr('Arriving around'),
        'yourOrder': tr('Your order'),
      };

  /// What the widget is sent for [content]. Exposed for tests.
  static Map<String, Object?> payloadFor(LiveOrderCardContent content) => {
        'orderId': content.orderId,
        'reference': content.reference,
        'restaurant': content.restaurantName,
        ...content.toActivityState(),
        'labels': labels(),
      };

  @override
  Future<bool> show(LiveOrderCardContent content) async {
    await _invoke('update', payloadFor(content));
    // The widget is on the home screen, not the lock screen: the card stays.
    return false;
  }

  @override
  Future<void> clear(String orderId, {LiveOrderCardContent? last}) => _invoke('clear', {'labels': labels()});

  Future<void> _invoke(String method, Map<String, Object?> arguments) async {
    if (!_supported()) return;
    try {
      await _channel.invokeMethod<void>(method, arguments);
    } on MissingPluginException {
      // A build without the native side (or a test).
    } on PlatformException catch (e) {
      debugPrint('Order widget $method failed: ${e.code}');
    }
  }
}
