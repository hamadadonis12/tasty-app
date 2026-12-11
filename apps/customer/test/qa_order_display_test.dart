import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/order_words.dart';
import 'package:flutter_test/flutter_test.dart';

/// What the outside tester saw after ordering (QA TL-052, TL-058).
void main() {
  test('an order for later shows the time picked, on the restaurant clock (TL-052)', () {
    // 13:00 in Kinshasa is 12:00 UTC.
    final order = CustomerOrder.fromJson(const {
      'id': 'o-1',
      'status': 'scheduled',
      'is_scheduled': true,
      'scheduled_for': '2026-12-11T12:00:00+00:00',
      'scheduled_local': {'date': '2026-12-11', 'time': '13:00', 'timezone': 'Africa/Kinshasa'},
    });

    final when = OrderWords.scheduledWhen(order);
    expect(when, startsWith('11/12 13:00'));
    // On a phone whose clock is not Kinshasa's, it says whose time it is.
    final phoneOffset = DateTime.parse('2026-12-11T12:00:00Z').toLocal().timeZoneOffset;
    if (phoneOffset != const Duration(hours: 1)) {
      expect(order.scheduledOnOtherClock, isTrue);
      expect(when, contains('Kinshasa'));
    } else {
      expect(when, '11/12 13:00');
    }
  });

  test('an older API without the local time still shows a time', () {
    final order = CustomerOrder.fromJson(const {
      'id': 'o-2',
      'status': 'scheduled',
      'scheduled_for': '2026-12-11T12:00:00+00:00',
    });

    expect(OrderWords.scheduledWhen(order), matches(RegExp(r'^\d\d/\d\d \d\d:\d\d$')));
  });

  test('the slot picker says whose clock its times are on only when it differs', () {
    final slots = DeliverySlots.fromJson(const {
      'enabled': true,
      'timezone': 'Africa/Kinshasa',
      'days': [
        {
          'date': '2026-12-11',
          'slots': [
            {'starts_at': '2026-12-11T12:00:00+00:00', 'local_time': '13:00'},
          ],
        },
      ],
    });
    final phone = DateTime.parse('2026-12-11T12:00:00Z').toLocal();
    final sameClock = phone.hour == 13 && phone.minute == 0;

    expect(slots.otherClockCity, sameClock ? isNull : 'Kinshasa');
  });

  test('after ordering, the amount to pay still includes the tip (TL-058)', () {
    // Checkout confirmed 40,300 FC: 39,300 FC of food and delivery and a
    // 1,000 FC tip.
    final order = CustomerOrder.fromJson(const {
      'id': 'o-3',
      'status': 'placed',
      'total_centimes': 3930000,
      'tip_centimes': 100000,
      'amount_due_centimes': 4030000,
      'totals': {
        'subtotal_centimes': 3680000,
        'delivery_fee_centimes': 250000,
        'total_centimes': 3930000,
        'tip_centimes': 100000,
        'amount_due_centimes': 4030000,
      },
    });

    expect(order.amountDue, 4030000);
    expect(order.amountDue - order.totalCentimes, order.tipCentimes);
  });
}
