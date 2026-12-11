import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/order_history_screen.dart';
import 'package:customer/features/orders/orders_controller.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// The Orders tab shows active and scheduled orders first, and an order
/// placed after it was built (TL-037).
void main() {
  test('an order for later is still to come, not past', () {
    final scheduled = CustomerOrder.fromJson(const {
      'id': 'o-later',
      'reference': 'TL-LATER1',
      'status': 'scheduled',
      'is_active': false,
      'is_scheduled': true,
    });
    final cancelled = CustomerOrder.fromJson(const {
      'id': 'o-gone',
      'reference': 'TL-GONE01',
      'status': 'cancelled',
      'is_active': false,
      'is_scheduled': false,
    });

    expect(OrdersController.isOpen(scheduled), isTrue);
    expect(OrdersController.isOpen(cancelled), isFalse);
  });

  testWidgets('an order placed after the tab was built appears at its top', (tester) async {
    final backend = FakeBackend();
    final session = await signedInSession(backend);
    addTearDown(teardownFakeBackend);
    await tester.binding.setSurfaceSize(const Size(390, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const CustomerOrderHistoryScreen()));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('history-empty')), findsOneWidget);

    // Placed elsewhere (checkout), as the tab sits in the background.
    final placed = (await session.ordering.placeOrder(
      branchId: 'branch-burger',
      addressId: 'address-1',
      lines: const [CartLineRequest(itemId: 'item-burger', quantity: 1)],
      idempotencyKey: 'orders-tab',
    ))
        .valueOrNull!;
    await session.refreshActiveOrder();
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('history-empty')), findsNothing);
    expect(find.text('Active'), findsOneWidget);
    expect(find.text(placed.reference), findsOneWidget);
    expect(CustomerServices.instance.orders.active.map((o) => o.id), contains(placed.id));
  });
}
