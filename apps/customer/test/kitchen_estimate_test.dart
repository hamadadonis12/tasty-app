import 'package:customer/domain/models/order_models.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:flutter_test/flutter_test.dart';

/// Prep time from the POS or the kitchen (close-out): before a driver is
/// found, the server's arrival estimate comes from the kitchen's "ready in
/// 25 minutes", and the tracking screen and the Live Activity window follow
/// it. The delivery's own estimate wins once there is one.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Map<String, dynamic> trackingJson({String? kitchen, String? delivery}) => {
        'order': {
          'id': 'order-1',
          'reference': 'TL-1000',
          'status': 'preparing',
          'is_active': true,
          'estimated_arrival_at': kitchen,
        },
        'delivery': delivery == null ? null : {'stage': 'offer_pending', 'dropoff_eta_at': delivery},
        'poll_after_seconds': 5,
      };

  test('the kitchen estimate is read, and the delivery estimate wins', () {
    final kitchenOnly = OrderTracking.fromJson(trackingJson(kitchen: '2026-12-12T12:45:00Z'));
    expect(kitchenOnly.dropoffEtaAt, isNull);
    // Read as local time; the same moment.
    expect(kitchenOnly.arrivalEtaAt?.toUtc(), DateTime.utc(2026, 12, 12, 12, 45));

    final withDriver = OrderTracking.fromJson(
      trackingJson(kitchen: '2026-12-12T12:45:00Z', delivery: '2026-12-12T12:52:00Z'),
    );
    expect(withDriver.arrivalEtaAt?.toUtc(), DateTime.utc(2026, 12, 12, 12, 52));

    expect(OrderTracking.fromJson(trackingJson()).arrivalEtaAt, isNull);
  });

  test('the Live Activity window follows the kitchen estimate before a driver', () {
    final order = CustomerOrder.fromJson({
      'id': 'order-1',
      'reference': 'TL-1000',
      'status': 'preparing',
      'is_active': true,
      'restaurant': 'Burger Lab',
      'fulfilment': 'delivery',
    });
    final tracking = OrderTracking.fromJson(trackingJson(kitchen: '2026-12-12T12:47:00Z'));

    final content = LiveOrderCard.contentFor(order, tracking, now: DateTime.utc(2026, 12, 12, 12, 10))!;
    // The server's rule: from the five-minute mark at or before the estimate
    // minus five minutes, for fifteen minutes.
    expect(content.etaFrom, DateTime.utc(2026, 12, 12, 12, 40));
    expect(content.etaTo, DateTime.utc(2026, 12, 12, 12, 55));
    expect(content.onTime, isTrue);

    // A new prep time ("10 more minutes") moves it.
    final later = OrderTracking.fromJson(trackingJson(kitchen: '2026-12-12T12:58:00Z'));
    final moved = LiveOrderCard.contentFor(order, later, now: DateTime.utc(2026, 12, 12, 12, 30))!;
    expect(moved.etaFrom, DateTime.utc(2026, 12, 12, 12, 50));
  });
}
