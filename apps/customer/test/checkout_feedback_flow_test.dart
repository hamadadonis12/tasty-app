import 'package:customer/gallery/screen_catalog.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/live_order_tracking_screen.dart';
import 'package:customer/screens/customer/order_history_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/order_feedback_sheet.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Post-checkout navigation and the feedback sheet that replaced the two
/// removed full-screen pages (Order Confirmed, Rate Your Experience).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() async {
    installFakeNetworkImages();
    await CartController.instance.resetDemo();
  });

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

  /// Placing an order starts the tracking simulation (a periodic timer) and
  /// tracking's banner schedules a 4s auto-dismiss. Both must be finished
  /// before the test ends, or the binding fails on a pending timer.
  Future<void> settleOrderTimers(WidgetTester tester) async {
    CartController.instance.markActiveOrderReceived();
    await tester.pump();
    await tester.pump(const Duration(seconds: 5));
  }

  group('removed screens', () {
    test('neither removed screen is in the gallery or production matrix', () {
      final slugs = screenCatalog.map((e) => e.slug);
      expect(slugs, isNot(contains('order_success_celebration')));
      expect(slugs, isNot(contains('rate_your_experience')));

      final production = productionScreens.map((e) => e.slug);
      expect(production, isNot(contains('order_success_celebration')));
      expect(production, isNot(contains('rate_your_experience')));
    });

    test('the customer production matrix covers 28 screens', () {
      // 30 before, minus Order Success and Rate Your Experience. At
      // 5 widths x 3 text scales that is the 420-cell customer matrix.
      final customer = productionScreens.where(
        (e) => e.surface == AppSurface.customer,
      );
      expect(customer.length, 28);
    });
  });

  group('checkout navigation', () {
    testWidgets('a successful checkout lands on live tracking, not a '
        'confirmation page', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      expect(find.byType(LiveOrderTrackingScreen), findsOneWidget);
      expect(find.byType(CheckoutPaymentScreen), findsNothing);
      // The order really was placed.
      expect(CartController.instance.activeOrder, isNotNull);
      await settleOrderTimers(tester);
    });

    testWidgets('Back cannot return to the completed checkout', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      // Checkout was replaced, so it is not underneath tracking any more.
      final popped = await tester.binding.handlePopRoute();
      await tester.pump(const Duration(milliseconds: 600));
      expect(
        popped && find.byType(CheckoutPaymentScreen).evaluate().isNotEmpty,
        isFalse,
        reason: 'Back must not reopen a checkout that was already paid',
      );
      await settleOrderTimers(tester);
    });

    testWidgets('a double tap places exactly one order', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());

      final cta = find.textContaining('Confirm Order');
      await tester.tap(cta);
      // Second tap before the first settles.
      await tester.tap(cta, warnIfMissed: false);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      expect(CartController.instance.pastOrders.length, 3);
      expect(find.byType(LiveOrderTrackingScreen), findsOneWidget);
      await settleOrderTimers(tester);
    });
  });

  group('feedback', () {
    /// Places an order and returns its id.
    String placeOrder() {
      CartController.instance.seedIfEmpty();
      final order = CartController.instance.placeOrder(
        deliveryFee: 2.0,
        serviceFee: 0.5,
        paymentLabel: 'Orange Money',
      );
      return order.orderId;
    }

    testWidgets('delivered tracking exposes "Rate your order"', (tester) async {
      placeOrder();
      // Drive the simulation to delivered.
      CartController.instance.jumpSimToProgress(1.0);

      await pump(tester, const LiveOrderTrackingScreen());
      expect(find.text('Rate your order'), findsOneWidget);
      await settleOrderTimers(tester);
    });

    testWidgets('a completed order exposes "Rate order"', (tester) async {
      placeOrder();
      CartController.instance.markActiveOrderReceived();

      await pump(tester, const OrderHistoryScreen());
      expect(find.text('Rate order'), findsWidgets);
      await settleOrderTimers(tester);
    });

    testWidgets('both entry points open the same sheet, and submitting '
        'stores the rating against that order', (tester) async {
      final orderId = placeOrder();
      CartController.instance.markActiveOrderReceived();

      await pump(tester, const OrderHistoryScreen());
      await tester.tap(find.text('Rate order').first);
      await tester.pumpAndSettle();

      // One shared sheet implementation.
      expect(find.text('Rate your order'), findsOneWidget);
      expect(find.text('Submit feedback'), findsOneWidget);
      // No tipping: it would need a payment backend to be real.
      expect(find.textContaining('tip', findRichText: true), findsNothing);

      // Submit stays disabled until both ratings are given.
      final submit = tester.widget<FilledButton>(
        find.ancestor(
          of: find.text('Submit feedback'),
          matching: find.byType(FilledButton),
        ),
      );
      expect(submit.onPressed, isNull);

      await tester.tap(find.byTooltip('Food: 4 stars'));
      await tester.tap(find.byTooltip('Delivery: 5 stars'));
      await tester.pump();
      await tester.tap(find.text('Submit feedback'));
      await tester.pumpAndSettle();

      final rating = CartController.instance.ratingFor(orderId);
      expect(rating, isNotNull);
      expect(rating!.foodStars, 4);
      expect(rating.driverStars, 5);
      await settleOrderTimers(tester);
    });

    testWidgets('a rated order shows "Rated"', (tester) async {
      final orderId = placeOrder();
      CartController.instance.markActiveOrderReceived();
      CartController.instance.submitRating(
        orderId: orderId,
        foodStars: 5,
        driverStars: 5,
      );

      await pump(tester, const OrderHistoryScreen());
      expect(find.text('Rated'), findsWidgets);
      await settleOrderTimers(tester);
    });

    testWidgets('"Maybe later" dismisses without saving', (tester) async {
      final orderId = placeOrder();
      CartController.instance.markActiveOrderReceived();

      await pump(tester, const OrderHistoryScreen());
      await tester.tap(find.text('Rate order').first);
      await tester.pumpAndSettle();

      await tester.tap(find.byTooltip('Food: 3 stars'));
      await tester.pump();
      await tester.tap(find.text('Maybe later'));
      await tester.pumpAndSettle();

      expect(CartController.instance.isRated(orderId), isFalse);
      expect(find.text('Submit feedback'), findsNothing);
      await settleOrderTimers(tester);
    });

    test('Reset demo clears submitted ratings', () async {
      final orderId = placeOrder();
      CartController.instance.submitRating(
        orderId: orderId,
        foodStars: 5,
        driverStars: 4,
      );
      expect(CartController.instance.isRated(orderId), isTrue);

      await CartController.instance.resetDemo();
      expect(CartController.instance.isRated(orderId), isFalse);
      expect(CartController.instance.ratingFor(orderId), isNull);
    });

    testWidgets('the sheet says the rating stays on the device', (
      tester,
    ) async {
      await pump(
        tester,
        Builder(
          builder: (context) => TextButton(
            onPressed: () => showOrderFeedbackSheet(
              context,
              orderId: 'TL-1',
              restaurantName: 'Burger Lab',
            ),
            child: const Text('open'),
          ),
        ),
      );
      await tester.tap(find.text('open'));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('demo-feedback-notice')), findsOneWidget);
    });
  });
}
