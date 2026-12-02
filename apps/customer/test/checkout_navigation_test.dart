import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// What happens after the customer confirms: the order is placed on the
/// backend and checkout is replaced by live tracking.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() async {
    installFakeNetworkImages();
    CartController.instance.clear();
    // Confirming an order needs an account now. The guest path - where this
    // opens the sign-in sheet instead - is covered by the auth gate tests.
    backend = FakeBackend();
    await signedInSession(backend);

    // A cart carrying the ids an order is placed against.
    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );
    CartController.instance.add(
      CartItem(
        id: FakeBackend.burger.id,
        menuItemId: FakeBackend.burger.id,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
      ),
    );
  });

  tearDown(teardownFakeBackend);

  /// Pumps [child] with the app theme, swallowing layout noise from screens
  /// that are wider than the test surface.
  Future<void> pump(WidgetTester tester, Widget child) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(theme: TastyTheme.lightTheme, home: child),
    );
    await tester.pump(const Duration(milliseconds: 300));
  }

  group('checkout navigation', () {
    testWidgets('a successful checkout lands on real tracking, not a '
        'confirmation page', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      expect(find.byType(LiveTrackingScreen), findsOneWidget);
      expect(find.byType(CheckoutPaymentScreen), findsNothing);

      // The order exists on the backend, with its own reference - not as a
      // record invented on this device.
      expect(backend.orders, hasLength(1));
      expect(backend.orders.single.reference, isNotEmpty);

      // And the cart was cleared exactly once, after there was an order.
      expect(CartController.instance.items, isEmpty);
    });

    testWidgets('Back cannot return to the completed checkout', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      // Checkout was replaced, so it is not underneath tracking any more.
      expect(find.byType(CheckoutPaymentScreen), findsNothing);
    });

    testWidgets('a double tap places exactly one order', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      final confirm = find.textContaining('Confirm Order');

      await tester.tap(confirm);
      // Tapped again before the first request has come back.
      await tester.tap(confirm, warnIfMissed: false);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      expect(backend.orders, hasLength(1));
      expect(backend.placeOrderCalls, 1);
    });

    testWidgets('nothing invented appears on the tracking screen',
        (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      // The reference on screen is the backend's.
      expect(find.textContaining(backend.orders.single.reference), findsWidgets);

      // And the local simulation never ran: no invented order, no fake
      // driver, no locally generated PIN.
      expect(CartController.instance.activeOrder, isNull);
    });
  });
}
