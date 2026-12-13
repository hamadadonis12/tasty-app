import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/catalogue/branch_state_label.dart';
import 'package:customer/features/catalogue/city_clock.dart';
import 'package:customer/features/orders/order_receipt_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// Staging QA R10 (app part), P10 and D15 (app part): a pick-up order said
/// "the delivery fee depends on how far you are", and restaurant and order
/// times were on the phone's clock with "UTC+02:00" while the portal and
/// admin showed Kinshasa time.
void main() {
  group('restaurant and order times on the city\'s clock', () {
    setUp(() => CityClock.followPhone = false);
    tearDown(() => CityClock.followPhone = true);

    test('an opening time reads as the restaurant\'s clock', () {
      // 17:00 UTC is 18:00 in Kinshasa.
      expect(BranchStateText.hhmm(DateTime.utc(2026, 12, 11, 17)), '18:00');
    });

    testWidgets('a receipt names the city, not an offset', (tester) async {
      late String label;
      await tester.pumpWidget(MaterialApp(
        home: Builder(builder: (context) {
          label = orderTimeLabel(MaterialLocalizations.of(context), DateTime.utc(2026, 12, 11, 8, 25));
          return const SizedBox();
        }),
      ));

      expect(label, contains('9:25'));
      expect(label, endsWith('(Kinshasa time)'));
      expect(label, isNot(contains('UTC')));
    });
  });

  group('a pick-up order (R10)', () {
    late FakeBackend backend;

    setUp(() async {
      backend = FakeBackend();
      await signedInSession(backend);
      installCases();
    });

    tearDown(teardownFakeBackend);

    CustomerOrder order({required String fulfilment}) => CustomerOrder(
          id: 'o-$fulfilment',
          reference: 'TL-PICK01',
          status: 'delivered',
          isActive: false,
          totalCentimes: 1000000,
          itemCount: 1,
          restaurant: 'Burger Lab',
          branch: 'Gombe',
          fulfilment: fulfilment,
          placedAt: DateTime.now().subtract(const Duration(hours: 2)),
          deliveredAt: DateTime.now().subtract(const Duration(hours: 1)),
          totals: const OrderTotals(
            subtotalCentimes: 1000000,
            deliveryFeeCentimes: 0,
            discountCentimes: 0,
            loyaltyPointsRedeemed: 0,
            totalCentimes: 1000000,
            deliveryFeeBasis: 'flat_placeholder',
          ),
          items: const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1000000, lineTotalCentimes: 1000000)],
        );

    Future<void> open(WidgetTester tester, String id) async {
      await tester.binding.setSurfaceSize(const Size(390, 1800));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: OrderReceiptScreen(orderId: id)));
      await tester.pumpAndSettle();
    }

    testWidgets('says nothing about a delivery fee', (tester) async {
      backend.orders.add(order(fulfilment: 'pickup'));
      await open(tester, 'o-pickup');

      expect(find.byKey(const Key('receipt-fee-basis')), findsNothing);
      expect(find.text('Delivery'), findsNothing);
    });

    testWidgets('a delivery still explains its fee', (tester) async {
      backend.orders.add(order(fulfilment: 'delivery'));
      await open(tester, 'o-delivery');

      expect(find.byKey(const Key('receipt-fee-basis')), findsOneWidget);
    });
  });
}
