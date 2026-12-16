import 'package:flutter/foundation.dart';
import 'package:tastylife_push/tastylife_push.dart' show RemoteMessage;

import '../domain/models/order_models.dart';
import '../state/app_state.dart';
import 'live_order_card.dart';
import 'live_order_notification.dart';

/// An order push, read for the lock-screen card while the app is closed
/// (Android).
///
/// The API's order pushes carry, besides the notification itself, the
/// order's new status, its restaurant and reference, and the delivery's
/// estimate and driver - first name, vehicle model and plate - when there
/// are any (PushNotifier::sendOrderMessage).
/// That is enough to bring the card up to date without opening the app; the
/// next time the app runs it reads the order properly. On Android the card
/// and the home screen widget are redrawn from the same push by the Android
/// side itself (OrderPushReceiver.kt), which follows the same mapping.
class OrderPushUpdate {
  const OrderPushUpdate._();

  /// Whether [data] is an order push at all.
  /// "order.card" is the silent update for a card whose window, lateness or
  /// driver changed without a new status (docs/ops/live-updates.md).
  static bool isOrderPush(Map<String, String> data) =>
      (data['type'] == 'order.changed' || data['type'] == 'order.card') &&
      (data['order_id'] ?? '').isNotEmpty &&
      (data['status'] ?? '').isNotEmpty;

  /// Whether the order in [data] has ended: the card goes.
  static bool ends(Map<String, String> data) => data['status'] == 'delivered' || data['status'] == 'cancelled';

  /// What the card says, in the same words as the tracking screen, or null
  /// for anything that is not a live order.
  static LiveOrderCardContent? contentFrom(Map<String, String> data, {required DateTime now}) {
    if (!isOrderPush(data) || ends(data)) return null;

    final status = data['status']!;
    final order = CustomerOrder(
      id: data['order_id']!,
      reference: data['reference'] ?? '',
      status: status,
      isActive: true,
      totalCentimes: 0,
      itemCount: 0,
      restaurant: (data['restaurant'] ?? '').isEmpty ? null : data['restaurant'],
    );
    final driver = data['driver'] ?? '';
    final tracking = OrderTracking(
      orderId: order.id,
      reference: order.reference,
      status: status,
      isActive: true,
      pollAfterSeconds: 5,
      dropoffEtaAt: DateTime.tryParse(data['eta_at'] ?? ''),
      driverFirstName: driver.isEmpty ? null : driver,
      driverVehicleModel: (data['vehicle_model'] ?? '').isEmpty ? null : data['vehicle_model'],
      driverPlate: (data['plate'] ?? '').isEmpty ? null : data['plate'],
    );

    return LiveOrderCard.contentFor(order, tracking, now: now);
  }
}

/// Firebase runs this for a push that arrives while the app is in the
/// background or closed (registered in main.dart, Android only). It runs on
/// its own, without the app: only the card is touched.
@pragma('vm:entry-point')
Future<void> customerBackgroundMessage(RemoteMessage message) async {
  final data = message.data.map((key, value) => MapEntry(key, '$value'));
  if (!OrderPushUpdate.isOrderPush(data)) return;

  // Android draws the card and the widget from the same push itself
  // (OrderPushReceiver.kt), in the card's own layout and the app's words
  // (Live Activity v2). Drawing it here as well would replace that card with
  // the plugin's plain notification.
  if (defaultTargetPlatform == TargetPlatform.android) return;

  try {
    // The card in the language the app was last shown in.
    await AppState.instance.restoreLanguage(phoneLocales: const []);

    final card = LiveOrderNotification.instance;
    await card.initInBackground();

    if (OrderPushUpdate.ends(data)) {
      await card.clear();
      return;
    }

    final content = OrderPushUpdate.contentFrom(data, now: DateTime.now());
    if (content == null) return;

    await card.update(
      restaurantName: content.restaurantName,
      headline: content.headline,
      etaWindow: content.etaWindow,
      driverName: content.driverName,
      driverVehicle: '',
      progress: content.progress,
      onTime: content.onTime,
      // The push itself already rang; the card changes quietly.
      alert: false,
      content: content,
    );
  } catch (e) {
    debugPrint('Background order update failed: $e');
  }
}
