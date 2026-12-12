import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../widgets/tasty_brand_logos.dart';
import 'live_activity.dart';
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
///   update {orderId, logoAsset, appLogoAsset, labels, ...the Live Activity's
///           state fields (restaurant, headline, status, step, stepFraction,
///           etaFrom, etaTo, onTime, driverName, vehicleModel, plate,
///           driverAvatar, reference, deepLink)}
///   clear {labels}
///
/// The same layout as the iPhone Live Activity: restaurant and TastyLife
/// logo, the status sentence, the arrival window in large type with "On
/// time" / "Running late", the three-part bar, and the driver (or, before
/// one, the restaurant's logo and the order reference) with "Track order".
/// `labels` are the widget's own words in the app's language ("No active
/// order", "Order", "On time", "Track order"...), so the native side needs no
/// translations of its own. The logos are assets bundled with the app; the
/// native side reads them from the app's own files. On Android a closed
/// app's widget is also brought up to date by the order push itself
/// (OrderPushReceiver.kt).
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
        'yourOrder': tr('Your order'),
        ...LiveActivityMirror.labels(),
        // The sentence for an order moved on while the app is closed
        // (Android, OrderPushReceiver.sentenceFor): the app's words, with
        // {restaurant} filled in there.
        'theRestaurant': tr('The restaurant'),
        'sentencePlaced': tr('Waiting for {restaurant} to accept your order'),
        'sentencePreparing': tr('{restaurant} is preparing your order'),
        'sentenceReady': tr('Your order is ready for its driver'),
        'sentenceDispatched': tr('A driver is collecting your order'),
        'sentencePickedUp': tr('Your order is on the way'),
        'sentenceOther': tr('Follow your order'),
      };

  /// What the widget is sent for [content]. Exposed for tests.
  static Map<String, Object?> payloadFor(LiveOrderCardContent content) => {
        'orderId': content.orderId,
        ...content.toActivityState(),
        'logoAsset': content.logoAsset,
        'appLogoAsset': TastyLogoAssets.tastyLife,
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
