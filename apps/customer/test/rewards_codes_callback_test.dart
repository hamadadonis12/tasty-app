import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/rewards/my_codes_screen.dart';
import 'package:customer/features/rewards/rewards_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// Goodwill points with their reason (plan S5), "My codes" into checkout
/// (plan A2), and the call-back row from the server's calls_allowed_until.
void main() {
  late FakeBackend backend;

  setUp(() {
    installFakeNetworkImages();
    CartController.instance.clear();
    ChosenDiscountCode.clear();
    backend = FakeBackend();
  });

  tearDown(() {
    ChosenDiscountCode.clear();
    CartController.instance.clear();
    TrackingController.now = DateTime.now;
    teardownFakeBackend();
  });

  Future<void> pump(WidgetTester tester, Widget home, {Size size = const Size(390, 1200), double text = 1}) async {
    await tester.binding.setSurfaceSize(size);
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(text)),
        child: child!,
      ),
      home: home,
    ));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));
  }

  void fillBag() {
    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );
    CartController.instance.add(CartItem(
      id: FakeBackend.burger.id,
      menuItemId: FakeBackend.burger.id,
      name: FakeBackend.burger.name,
      price: FakeBackend.burger.priceCentimes / 100,
      image: '',
    ));
  }

  final endOfYear = DateTime(2026, 12, 31, 12);

  List<MyDiscountCode> codes({bool? appliesHere, bool? appliesThere}) => [
        MyDiscountCode(
          code: 'WELCOME10',
          label: '10% off',
          minSubtotalMinor: 1000000,
          endsAt: endOfYear,
          appliesToBag: appliesHere,
        ),
        MyDiscountCode(
          code: 'SORRY500',
          label: '5 000 FC off',
          restaurantId: 'r-other',
          restaurantName: 'Chez Maman',
          firstOrderOnly: true,
          forYou: true,
          appliesToBag: appliesThere,
          bagMessage: appliesThere == false ? 'That discount code is for a different restaurant.' : null,
        ),
      ];

  group('goodwill points say why (S5)', () {
    final goodwill = [
      const LoyaltyEntry(id: 'g1', reason: 'goodwill', points: 200, goodwillReason: 'late_order'),
      const LoyaltyEntry(id: 'g2', reason: 'goodwill', points: 150, goodwillReason: 'missing_item'),
      const LoyaltyEntry(id: 'g3', reason: 'goodwill', points: 100, goodwillReason: 'quality'),
      // Given before support chose a reason.
      const LoyaltyEntry(id: 'g4', reason: 'goodwill', points: 50),
    ];

    testWidgets('each line reads as a credit with its reason, and older gifts keep their words', (tester) async {
      await signedInSession(backend);
      backend.loyaltyEntries = goodwill;
      await pump(tester, const CustomerRewardsScreen());

      expect(find.text('Late order credit'), findsOneWidget);
      expect(find.text('Missing item credit'), findsOneWidget);
      expect(find.text('Food quality credit'), findsOneWidget);
      expect(find.text('A gift from TastyLife'), findsOneWidget);
      expect(find.text('+200'), findsOneWidget);
    });

    testWidgets('in French too', (tester) async {
      AppLocale.override = 'fr';
      addTearDown(() => AppLocale.override = 'en');
      await signedInSession(backend);
      backend.loyaltyEntries = goodwill;
      await pump(tester, const CustomerRewardsScreen());

      expect(find.text('Geste pour une commande en retard'), findsOneWidget);
      expect(find.text('Geste pour un article manquant'), findsOneWidget);
      expect(find.text('Mes codes'), findsOneWidget);
    });
  });

  group('My codes (A2)', () {
    testWidgets('Rewards opens My codes: each code with what it takes off and its conditions', (tester) async {
      await signedInSession(backend);
      backend.myCodes = codes();
      await pump(tester, const CustomerRewardsScreen());

      await tester.tap(find.byKey(const Key('rewards-my-codes')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));

      expect(find.byType(MyCodesScreen), findsOneWidget);
      // No bag: the list is asked without one, and says when a code is used.
      expect(backend.lastMyCodesBranchId, isNull);
      expect(find.byKey(const Key('my-codes-empty-bag')), findsOneWidget);

      expect(find.text('WELCOME10'), findsOneWidget);
      expect(find.text('10% off'), findsOneWidget);
      expect(find.text('Orders from 10 000 FC'), findsOneWidget);
      expect(find.text('Until 31/12/2026'), findsOneWidget);

      expect(find.text('SORRY500'), findsOneWidget);
      expect(find.text('Just for you'), findsOneWidget);
      expect(find.text('Only at Chez Maman'), findsOneWidget);
      expect(find.text('First order only'), findsOneWidget);
      // Nothing about a bag there is not.
      expect(find.byKey(const Key('my-code-WELCOME10-bag')), findsNothing);
    });

    testWidgets('with an empty bag, a tapped code waits for the next checkout, and is in its field', (tester) async {
      await signedInSession(backend);
      backend.myCodes = codes();
      await pump(tester, const MyCodesScreen());

      await tester.tap(find.byKey(const Key('my-code-WELCOME10')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));

      expect(find.text('WELCOME10 will be used at your next checkout.'), findsOneWidget);
      expect(find.byKey(const Key('my-code-WELCOME10-chosen')), findsOneWidget);
      expect(find.byType(CheckoutPaymentScreen), findsNothing);
      expect(ChosenDiscountCode.code, 'WELCOME10');

      // Later, with a bag: checkout starts with it, priced by the server.
      fillBag();
      await pump(tester, const CheckoutPaymentScreen(), size: const Size(390, 2600));
      await tester.pump(const Duration(milliseconds: 600));

      expect(backend.lastQuotedDiscountCode, 'WELCOME10');
      expect(find.byKey(const Key('checkout-discount-message')), findsOneWidget);
      expect(find.textContaining('WELCOME10 applied'), findsOneWidget);

      // Taken out: it does not come back at the next checkout.
      await tester.ensureVisible(find.byKey(const Key('checkout-discount-remove')));
      await tester.tap(find.byKey(const Key('checkout-discount-remove')));
      await tester.pump(const Duration(milliseconds: 600));
      expect(ChosenDiscountCode.code, isNull);
    });

    testWidgets('with a bag, a code that works opens checkout with it; one that does not says why', (tester) async {
      await signedInSession(backend);
      fillBag();
      backend.myCodes = codes(appliesHere: true, appliesThere: false);
      // Tall enough for checkout, which this opens.
      await pump(tester, const MyCodesScreen(), size: const Size(390, 2600));

      // Asked about the bag's restaurant.
      expect(backend.lastMyCodesBranchId, 'branch-burger');
      expect(find.text('Tap a code to use it on your bag from Burger Lab.'), findsOneWidget);
      expect(find.text('Works with your bag'), findsOneWidget);
      expect(
        tester.widget<Text>(find.byKey(const Key('my-code-SORRY500-bag'))).data,
        'That discount code is for a different restaurant.',
      );

      await tester.tap(find.byKey(const Key('my-code-SORRY500')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byKey(const Key('my-codes-not-for-bag')), findsOneWidget);
      expect(find.byType(CheckoutPaymentScreen), findsNothing);
      expect(ChosenDiscountCode.code, isNull);

      await tester.tap(find.byKey(const Key('my-code-WELCOME10')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      expect(find.byType(CheckoutPaymentScreen), findsOneWidget);
      expect(backend.lastQuotedDiscountCode, 'WELCOME10');
      expect(find.textContaining('WELCOME10 applied'), findsOneWidget);
    });

    testWidgets('a guest is asked to sign in', (tester) async {
      installFakeBackend(backend);
      await pump(tester, const MyCodesScreen());

      expect(find.byKey(const Key('my-codes-guest')), findsOneWidget);
      expect(backend.calls, isNot(contains('myCodes')));
    });

    testWidgets('a failure offers to try again; no codes says so', (tester) async {
      await signedInSession(backend);
      backend.myCodesFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      await pump(tester, const MyCodesScreen());

      expect(find.byKey(const Key('my-codes-failed')), findsOneWidget);
      expect(find.text('No connection.'), findsOneWidget);

      backend.myCodesFailure = null;
      await tester.tap(find.byKey(const Key('my-codes-retry')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(find.byKey(const Key('my-codes-empty')), findsOneWidget);
    });

    testWidgets('at 320 px and twice the text size, nothing overflows', (tester) async {
      await signedInSession(backend);
      fillBag();
      backend.myCodes = codes(appliesHere: true, appliesThere: false);
      backend.loyaltyEntries = const [
        LoyaltyEntry(id: 'g1', reason: 'goodwill', points: 200, goodwillReason: 'wrong_item'),
      ];

      await pump(tester, const MyCodesScreen(), size: const Size(320, 900), text: 2);
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('my-code-WELCOME10')), findsOneWidget);
      await tester.ensureVisible(find.byKey(const Key('my-code-SORRY500')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('my-code-SORRY500')));
      await tester.pump(const Duration(milliseconds: 400));
      expect(tester.takeException(), isNull);

      await pump(tester, const CustomerRewardsScreen(), size: const Size(320, 900), text: 2);
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('rewards-my-codes')), findsOneWidget);
      await tester.scrollUntilVisible(find.text('Wrong item credit'), 200);
      expect(tester.takeException(), isNull);
    });
  });

  group('the call-back row follows calls_allowed_until', () {
    /// A delivered order, as the app finds it after being closed: no driver
    /// on the delivery any more, and none seen on this phone.
    void deliveredWhileAway({DateTime? callsUntil}) {
      final now = DateTime.now();
      backend.orders
        ..clear()
        ..add(CustomerOrder(
          id: 'order-1',
          reference: 'TL-1000',
          status: 'delivered',
          isActive: false,
          totalCentimes: 1000000,
          itemCount: 1,
          restaurant: 'Burger Lab',
          branch: 'Gombe',
          placedAt: now.subtract(const Duration(minutes: 50)),
          deliveredAt: now.subtract(const Duration(minutes: 10)),
          callsAllowedUntil: callsUntil,
          items: const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1000000, lineTotalCentimes: 1000000)],
        ));
      backend.orderStatus = 'delivered';
      backend.trackingActive = false;
      backend.trackingDriverFirstName = null;
      backend.deliveryStage = 'delivered';
      backend.trackingCallsAllowedUntil = callsUntil;
      // A way to call: a masked number (in-app calls are not set up in tests).
      backend.trackingDriverContact = '+243 81 000 0000';
    }

    Future<void> leave(WidgetTester tester) async {
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    }

    testWidgets('after the app was closed, the row is there while the server allows a call', (tester) async {
      await signedInSession(backend);
      installCases();
      deliveredWhileAway(callsUntil: DateTime.now().add(const Duration(minutes: 20)));
      await pump(tester, const LiveTrackingScreen(orderId: 'order-1'), size: const Size(390, 1600));

      expect(find.byKey(const Key('tracking-delivered')), findsOneWidget);
      expect(find.byKey(const Key('tracking-call-back')), findsOneWidget);
      // No driver's name seen on this phone: the row still reads.
      expect(find.text('Need to reach your driver?'), findsOneWidget);

      await leave(tester);
    });

    testWidgets('once the server\'s time is past, or it sends none, there is no row', (tester) async {
      await signedInSession(backend);
      installCases();
      deliveredWhileAway(callsUntil: DateTime.now().subtract(const Duration(minutes: 1)));
      await pump(tester, const LiveTrackingScreen(orderId: 'order-1'), size: const Size(390, 1600));
      expect(find.byKey(const Key('tracking-delivered')), findsOneWidget);
      expect(find.byKey(const Key('tracking-call-back')), findsNothing);
      await leave(tester);

      // Nobody to call (no driver, taken off the order, or calls off).
      deliveredWhileAway();
      await pump(tester, const LiveTrackingScreen(orderId: 'order-1'), size: const Size(390, 1600));
      expect(find.byKey(const Key('tracking-delivered')), findsOneWidget);
      expect(find.byKey(const Key('tracking-call-back')), findsNothing);
      await leave(tester);
    });

    testWidgets('the rule: the server\'s time, not one counted on the phone', (tester) async {
      await signedInSession(backend);
      final until = DateTime.now().add(const Duration(minutes: 5));
      deliveredWhileAway(callsUntil: until);
      final tracking = TrackingController(session: CustomerServices.instance.session, observeLifecycle: false);
      addTearDown(tracking.dispose);

      await tracking.start(orderId: 'order-1');

      expect(tracking.isFinished, isTrue);
      expect(tracking.lastDriverFirstName, isNull);
      expect(tracking.callsAllowedUntil, until);
      expect(tracking.canCallDriverAt(until.subtract(const Duration(seconds: 1))), isTrue);
      expect(tracking.canCallDriverAt(until), isFalse);
    });
  });
}
