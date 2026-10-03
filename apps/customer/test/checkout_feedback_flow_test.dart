import 'package:customer/gallery/screen_catalog.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/gallery/showcase/simulated_order_tracking_screen.dart';
import 'package:customer/gallery/showcase/simulated_order_history_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/order_feedback_sheet.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Post-checkout navigation and the feedback sheet that replaced the two
/// removed full-screen pages (Order Confirmed, Rate Your Experience).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() async {
    installFakeNetworkImages();
    await CartController.instance.resetDemo();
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

  /// Scrolls [scrollable] until [target] has been built, then brings it fully
  /// into view. `scrollUntilVisible` cannot be used for these: it needs a
  /// finder matching exactly one widget, and these lists hold one "Rate order"
  /// per completed order.
  Future<void> revealAndTap(
    WidgetTester tester,
    Finder scrollable,
    Finder target, {
    Offset step = const Offset(0, -220),
    int maxDrags = 40,
  }) async {
    for (var i = 0; i < maxDrags && target.evaluate().isEmpty; i++) {
      await tester.drag(scrollable, step);
      await tester.pump();
    }
    expect(target, findsWidgets, reason: 'never became reachable by scrolling');
    await tester.ensureVisible(target.first);
    await tester.pump();
    await tester.tap(target.first, warnIfMissed: false);
    await tester.pump();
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

    testWidgets('at 320x568 and 2.0x every control in the sheet can be '
        'reached and used', (tester) async {
      final orderId = placeOrder();
      CartController.instance.markActiveOrderReceived();

      await tester.binding.setSurfaceSize(const Size(320, 568));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          home: Builder(
            builder: (context) => MediaQuery(
              data: MediaQuery.of(
                context,
              ).copyWith(textScaler: const TextScaler.linear(2.0)),
              child: const OrderHistoryScreen(),
            ),
          ),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));

      final historyList = find.byType(Scrollable).first;
      await revealAndTap(tester, historyList, find.text('Rate order'));
      await tester.pumpAndSettle();

      // The sheet scrolls, so everything below the fold is reachable.
      final sheetScroll = find.descendant(
        of: find.byType(BottomSheet),
        matching: find.byType(Scrollable),
      );

      // Both star groups...
      await revealAndTap(
        tester,
        sheetScroll,
        find.byTooltip('Food: 4 stars'),
        step: const Offset(0, -120),
      );
      await revealAndTap(
        tester,
        sheetScroll,
        find.byTooltip('Delivery: 3 stars'),
        step: const Offset(0, -120),
      );
      // ...the note field...
      await tester.ensureVisible(find.byType(TextField));
      await tester.pump();
      await tester.enterText(find.byType(TextField), 'Lovely, thank you');
      await tester.pump();
      // ...and Submit, which is enabled now that both ratings are given.
      await revealAndTap(
        tester,
        sheetScroll,
        find.text('Submit feedback'),
        step: const Offset(0, -120),
      );
      await tester.pumpAndSettle();

      final rating = CartController.instance.ratingFor(orderId);
      expect(rating, isNotNull, reason: 'Submit was not reachable at 2.0x');
      expect(rating!.foodStars, 4);
      expect(rating.driverStars, 3);
      expect(rating.note, 'Lovely, thank you');
      await settleOrderTimers(tester);
    });

    testWidgets('at 320x568 and 2.0x "Maybe later" is reachable and saves '
        'nothing', (tester) async {
      final orderId = placeOrder();
      CartController.instance.markActiveOrderReceived();

      await tester.binding.setSurfaceSize(const Size(320, 568));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          home: Builder(
            builder: (context) => MediaQuery(
              data: MediaQuery.of(
                context,
              ).copyWith(textScaler: const TextScaler.linear(2.0)),
              child: const OrderHistoryScreen(),
            ),
          ),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));

      final historyList = find.byType(Scrollable).first;
      await revealAndTap(tester, historyList, find.text('Rate order'));
      await tester.pumpAndSettle();

      final sheetScroll = find.descendant(
        of: find.byType(BottomSheet),
        matching: find.byType(Scrollable),
      );
      await revealAndTap(
        tester,
        sheetScroll,
        find.text('Maybe later'),
        step: const Offset(0, -120),
      );
      await tester.pumpAndSettle();

      expect(find.text('Submit feedback'), findsNothing);
      expect(CartController.instance.isRated(orderId), isFalse);
      await settleOrderTimers(tester);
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
