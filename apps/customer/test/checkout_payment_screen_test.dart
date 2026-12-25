import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/features/checkout/payment_progress_sheet.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The checkout screen's ways to pay, points and discount code (tracker
/// CA-14, RM-21, audit G-127).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() {
    installFakeNetworkImages();
    backend = FakeBackend();
  });

  tearDown(() {
    AppLocale.override = 'en';
    teardownFakeBackend();
    CartController.instance.clear();
  });

  void addBurger() {
    CartController.instance.clear();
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
  }

  Future<void> pump(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 2600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(
        theme: TastyTheme.lightTheme,
        home: const CheckoutPaymentScreen(),
      ),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));
  }

  Future<void> settle(WidgetTester tester) async {
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));
  }

  String total(WidgetTester tester) =>
      tester.widget<Text>(find.byKey(const Key('checkout-total'))).data!;

  testWidgets(
    'offers cash and the networks the API offers, and no demo notice for a real gateway',
    (tester) async {
      await signedInSession(backend);
      addBurger();
      await pump(tester);

      expect(find.byKey(const Key('pay-cash')), findsOneWidget);
      expect(find.byKey(const Key('pay-mpesa')), findsOneWidget);
      expect(find.text('Cash'), findsOneWidget);

      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);

      expect(find.byKey(const Key('demo-payment-notice')), findsNothing);
      expect(find.text('Demo payment — nothing is charged.'), findsNothing);
    },
  );

  testWidgets('a network the API does not offer is not shown', (tester) async {
    backend.paymentOptions = const PaymentOptions(
      methods: [
        PaymentMethodOption(
          id: 'cash',
          label: 'Cash',
          prepaid: false,
          available: true,
        ),
        PaymentMethodOption(
          id: 'mpesa',
          label: 'M-Pesa',
          prepaid: true,
          available: false,
        ),
      ],
      defaultMethod: 'cash',
      simulated: false,
    );
    await signedInSession(backend);
    addBurger();
    await pump(tester);

    expect(find.byKey(const Key('pay-cash')), findsOneWidget);
    expect(find.byKey(const Key('pay-mpesa')), findsNothing);
  });

  testWidgets(
    'the demo notice shows only when the API says payments are simulated',
    (tester) async {
      backend.paymentOptions = PaymentOptions(
        methods: backend.paymentOptions.methods,
        defaultMethod: 'cash',
        simulated: true,
      );
      await signedInSession(backend);
      addBurger();
      await pump(tester);

      // Cash: nothing goes through the app to be simulated.
      expect(find.byKey(const Key('demo-payment-notice')), findsNothing);

      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);

      expect(find.byKey(const Key('demo-payment-notice')), findsOneWidget);
    },
  );

  testWidgets('a discount code is applied, shown and taken off the total', (
    tester,
  ) async {
    await signedInSession(backend);
    addBurger();
    await pump(tester);
    expect(total(tester), '10 000 FC');

    // Collapsed until asked for (plan C4).
    expect(find.byKey(const Key('checkout-discount-field')), findsNothing);
    await tester.tap(find.byKey(const Key('checkout-discount-open')));
    await tester.pump();
    await tester.enterText(
      find.byKey(const Key('checkout-discount-field')),
      'welcome10',
    );
    await tester.tap(find.byKey(const Key('checkout-discount-apply')));
    await settle(tester);

    expect(backend.lastQuotedDiscountCode, 'welcome10');
    expect(find.text('WELCOME10 applied: 850 FC off'), findsOneWidget);
    expect(find.byKey(const Key('checkout-code-discount')), findsOneWidget);
    expect(total(tester), '9 150 FC');
    expect(find.textContaining('Confirm Order  ·  9 150 FC'), findsOneWidget);

    await tester.tap(find.textContaining('Confirm order'));
    await settle(tester);
    await settle(tester);

    expect(backend.lastDiscountCode, 'welcome10');
    expect(backend.lastClientPayableCentimes, 915000);

    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(seconds: 10));
  });

  testWidgets('a refused discount code shows the reason the API gave', (
    tester,
  ) async {
    await signedInSession(backend);
    addBurger();
    await pump(tester);

    await tester.tap(find.byKey(const Key('checkout-discount-open')));
    await tester.pump();
    await tester.enterText(
      find.byKey(const Key('checkout-discount-field')),
      'NOPE',
    );
    await tester.tap(find.byKey(const Key('checkout-discount-apply')));
    await settle(tester);

    expect(
      tester
          .widget<Text>(find.byKey(const Key('checkout-discount-message')))
          .data,
      'That discount code does not exist.',
    );
    expect(total(tester), '10 000 FC');
  });

  testWidgets('points: the balance is shown and using them lowers the total', (
    tester,
  ) async {
    backend.loyaltyPoints = 1500;
    await signedInSession(backend);
    addBurger();
    await pump(tester);

    expect(find.text('1500 points available, worth 1 500 FC'), findsOneWidget);

    await tester.tap(find.byKey(const Key('checkout-use-points')));
    await settle(tester);

    expect(backend.lastQuotedLoyaltyPoints, 1500);
    expect(find.text('1500 points take 1 500 FC off'), findsOneWidget);
    expect(find.byKey(const Key('checkout-points-discount')), findsOneWidget);
    expect(total(tester), '8 500 FC');
  });

  testWidgets(
    'a mobile-money order is paid from checkout before tracking opens',
    (tester) async {
      await signedInSession(backend);
      addBurger();
      await pump(tester);

      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);
      await tester.tap(find.textContaining('Confirm order'));
      await settle(tester);
      await settle(tester);

      expect(backend.lastPaymentMethod, 'mpesa');
      expect(find.byKey(const Key('checkout-pay-step')), findsOneWidget);
      expect(find.byType(LiveTrackingScreen), findsNothing);
      // The account's number, ready to use.
      expect(find.text('+243850000001'), findsOneWidget);

      await tester.tap(find.byKey(const Key('checkout-pay')));
      await tester.pump();
      await tester.pump(const Duration(seconds: 4));
      await settle(tester);

      expect(backend.startPaymentCalls, 1);
      expect(find.byType(LiveTrackingScreen), findsOneWidget);

      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    },
  );

  testWidgets('the payment step and the code read in French', (tester) async {
    AppLocale.override = 'fr';
    await signedInSession(backend);
    addBurger();
    await pump(tester);

    expect(find.text('Espèces'), findsNothing); // The label is the API's.
    expect(find.text('Vous avez un code ?'), findsOneWidget);
    await tester.tap(find.byKey(const Key('checkout-discount-open')));
    await tester.pump();
    expect(find.text('Code de réduction'), findsOneWidget);
    expect(find.text('Appliquer'), findsOneWidget);
    expect(find.text('Payez maintenant depuis votre téléphone'), findsWidgets);
  });

  group('the payment sheets after Confirm (as HungerStation)', () {
    setUp(() {
      CheckoutPaymentScreen.paymentSheets = true;
      CheckoutPaymentScreen.successHold = const Duration(milliseconds: 800);
      PaymentProgress.animate = false;
    });
    tearDown(() {
      CheckoutPaymentScreen.paymentSheets = false;
      CheckoutPaymentScreen.successHold = const Duration(milliseconds: 1500);
    });

    testWidgets('mobile money: processing, then payment successful, then tracking', (tester) async {
      await signedInSession(backend);
      addBurger();
      await pump(tester);

      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);
      await tester.tap(find.textContaining('Confirm order'));
      await settle(tester);
      await settle(tester);
      expect(find.byKey(const Key('checkout-pay-step')), findsOneWidget);

      await tester.tap(find.byKey(const Key('checkout-pay')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('payment-progress-processing')), findsOneWidget);
      expect(find.text('Processing your payment'), findsOneWidget);

      // The provider is asked after 3 seconds; the success sheet then stays
      // for 800 ms. Four seconds would already have opened tracking.
      await tester.pump(const Duration(seconds: 3));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('payment-progress-success')), findsOneWidget);
      expect(find.text('Payment successful'), findsOneWidget);
      expect(find.byType(LiveTrackingScreen), findsNothing);

      await tester.pump(const Duration(milliseconds: 800));
      await settle(tester);
      await settle(tester);
      expect(find.byKey(const Key('payment-progress-success')), findsNothing);
      expect(find.byType(LiveTrackingScreen), findsOneWidget);

      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    });

    testWidgets('cash: no processing step, "Order placed", then tracking', (tester) async {
      await signedInSession(backend);
      addBurger();
      await pump(tester);

      await tester.tap(find.textContaining('Confirm order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('payment-progress-processing')), findsNothing);
      expect(find.byKey(const Key('payment-progress-success')), findsOneWidget);
      expect(find.text('Order placed'), findsOneWidget);

      await tester.pump(const Duration(milliseconds: 800));
      await settle(tester);
      await settle(tester);
      expect(find.byType(LiveTrackingScreen), findsOneWidget);

      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    });
  });
}
