import 'dart:async';

import 'package:customer/state/api_service.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';

/// The order payload carries `verification_pin` — the customer's handoff code.
/// It was being written to the log in full, which would let anyone with device
/// logs complete someone else's delivery. These guard against it returning.
void main() {
  const pin = '8427';

  final order = ActiveOrder(
    orderId: 'TL-0001',
    restaurantName: 'Maison Kinshasa',
    items: const [
      CartItem(id: 'i1', name: 'Poulet Moambe', price: 12.5, image: ''),
    ],
    subtotal: 12.5,
    deliveryFee: 2,
    serviceFee: 1,
    paymentLabel: 'Cash',
    driverName: 'Ahmed',
    driverInitials: 'A',
    etaMinute: 22,
    verificationPin: pin,
  );

  /// Captures everything the code under test writes via debugPrint.
  Future<List<String>> captureLogs(Future<void> Function() body) async {
    final lines = <String>[];
    final original = debugPrint;
    debugPrint = (String? message, {int? wrapWidth}) {
      if (message != null) lines.add(message);
    };
    try {
      await body();
    } finally {
      debugPrint = original;
    }
    return lines;
  }

  test('saving an order never logs the verification PIN', () async {
    final lines = await captureLogs(
      () => ApiService.instance.saveOrderToDatabase(order),
    );

    expect(lines, isNotEmpty, reason: 'the call should still log something');
    for (final line in lines) {
      expect(line.contains(pin), isFalse,
          reason: 'handoff PIN leaked into logs: $line');
      expect(line.toLowerCase().contains('verification_pin'), isFalse,
          reason: 'PIN field name leaked into logs: $line');
    }
  });

  test('saving an order never logs the whole payload', () async {
    final lines = await captureLogs(
      () => ApiService.instance.saveOrderToDatabase(order),
    );

    for (final line in lines) {
      // A serialised payload would carry these together.
      final looksLikePayload =
          line.contains('"total"') || line.contains('"items"');
      expect(looksLikePayload, isFalse,
          reason: 'order payload serialised into logs: $line');
    }
  });

  test('the payload still carries the PIN — the server needs it', () {
    // The point is not that the PIN is unused, but that it never reaches a
    // log. It must still be sent to the backend for handover validation.
    final payload = ApiService.instance.buildOrderPayload(order);
    expect(payload['verification_pin'], pin);
    expect(payload['order_id'], 'TL-0001');
  });

  test('the order id is still logged, so the call stays traceable', () async {
    final lines = await captureLogs(
      () => ApiService.instance.saveOrderToDatabase(order),
    );
    expect(lines.any((l) => l.contains('TL-0001')), isTrue);
  });
}
