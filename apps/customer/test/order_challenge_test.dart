import 'package:customer/domain/models/order_models.dart';
import 'package:flutter_test/flutter_test.dart';

/// The monthly order challenge on the Points page (points rules).
void main() {
  test('reads progress, milestones and the next one; nothing when it is off', () {
    final balance = LoyaltyBalance.fromJson(const {
      'points': 1200,
      'challenge': {
        'enabled': true,
        'delivered': 2,
        'ends_at': '2026-12-31T23:00:00Z',
        'milestones': [
          {'orders': 2, 'points': 200, 'reached': true},
          {'orders': 3, 'points': 500, 'reached': false},
        ],
        'next': {'orders': 3, 'points': 500, 'orders_left': 1},
      },
    });

    final c = balance.challenge!;
    expect(c.delivered, 2);
    expect(c.milestones.first.reached, isTrue);
    expect(c.next!.ordersLeft, 1);
    expect(c.next!.points, 500);

    expect(LoyaltyBalance.fromJson(const {'points': 1, 'challenge': {'enabled': false}}).challenge, isNull);
    expect(LoyaltyBalance.fromJson(const {'points': 1}).challenge, isNull);
  });
}
