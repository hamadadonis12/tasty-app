import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/checkout/order_payment.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Paying at checkout (tracker CA-14, RM-21, RM-22, audit G-127).
///
/// The way to pay, the points and the discount code go to the API with the
/// order; the amount to pay is the API's, sent back so a tampered or stale
/// total is refused; and a mobile-money order is paid before the restaurant
/// sees it.
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CheckoutController checkout;

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);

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
        assetKey: FakeBackend.burger.assetKey,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
        quantity: 1,
      ),
    );

    checkout = CheckoutController(session: session);
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  group('the way to pay', () {
    test(
      'is cash unless the customer chooses otherwise, and goes with the order',
      () async {
        await checkout.loadPaymentOptions();
        await checkout.prepare();

        expect(checkout.paymentMethod, 'cash');
        expect(await checkout.place(), isTrue);
        expect(backend.lastPaymentMethod, 'cash');
        expect(checkout.needsPayment, isFalse);
      },
    );

    test('a network the API offers is sent as chosen', () async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();
      checkout.selectPaymentMethod('orange_money');

      expect(await checkout.place(), isTrue);
      expect(backend.lastPaymentMethod, 'orange_money');
    });

    test('a network the API does not offer cannot be chosen', () async {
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
      await checkout.loadPaymentOptions();

      checkout.selectPaymentMethod('mpesa');

      expect(checkout.paymentMethod, 'cash');
      expect(checkout.paymentOptions.available.map((m) => m.id), ['cash']);
    });

    test(
      'says nothing is charged only when the API says payments are simulated',
      () async {
        await checkout.loadPaymentOptions();
        checkout.selectPaymentMethod('mpesa');
        // A real gateway: no demo wording, whatever is chosen.
        expect(checkout.showsSimulatedPaymentNotice, isFalse);

        backend.paymentOptions = PaymentOptions(
          methods: backend.paymentOptions.methods,
          defaultMethod: 'cash',
          simulated: true,
        );
        await checkout.loadPaymentOptions();
        expect(checkout.showsSimulatedPaymentNotice, isTrue);

        // Cash charges nothing through the app, simulated or not.
        checkout.selectPaymentMethod('cash');
        expect(checkout.showsSimulatedPaymentNotice, isFalse);
      },
    );

    test('another way to pay is another order, with a new key', () async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();
      final cashKey = checkout.idempotencyKey;

      checkout.selectPaymentMethod('mpesa');
      await checkout.prepare();

      expect(checkout.idempotencyKey, isNot(cashKey));
    });

    test(
      'codes this build did not know are not mistaken for a lost connection',
      () {
        for (final wire in [
          'CURRENCY_NOT_ACCEPTED',
          'PAYMENT_METHOD_UNAVAILABLE',
          'PAYMENT_NOT_POSSIBLE',
          'DISCOUNT_CODE_INVALID',
        ]) {
          final code = ApiErrorCode.fromWire(wire);
          expect(code, isNot(ApiErrorCode.unknown), reason: wire);
          expect(code.isRetryable, isFalse, reason: wire);
        }
        expect(ApiErrorCode.discountCodeInvalid.needsCartReview, isTrue);
      },
    );
  });

  group('points', () {
    test(
      'the balance is shown and spending them lowers what is paid',
      () async {
        backend.loyaltyPoints = 2000;
        await checkout.prepare();
        expect(checkout.pointsBalance, 2000);
        expect(checkout.payableCentimes, 1000000);

        await checkout.setUsePoints(true);

        expect(backend.lastQuotedLoyaltyPoints, 2000);
        expect(checkout.loyalty!.discountCentimes, 200000);
        expect(checkout.payableCentimes, 800000);

        expect(await checkout.place(), isTrue);
        expect(backend.lastLoyaltyPoints, 2000);
        expect(backend.lastClientPayableCentimes, 800000);
        expect(backend.orders.single.totalCentimes, 800000);
      },
    );

    test('points the API refused are not sent with the order', () async {
      // More than the customer holds, as when they were spent elsewhere.
      backend.loyaltyPoints = 100;
      checkout.useLoyaltyPoints(500);
      await checkout.prepare();

      expect(checkout.loyalty!.valid, isFalse);
      expect(checkout.loyalty!.reason, 'insufficient_points');
      expect(checkout.payableCentimes, checkout.quote!.totalCentimes);

      expect(await checkout.place(), isTrue);
      expect(backend.lastLoyaltyPoints, 0);
    });

    test('turning them off prices the order without them', () async {
      backend.loyaltyPoints = 2000;
      await checkout.prepare();
      await checkout.setUsePoints(true);
      await checkout.setUsePoints(false);

      expect(backend.lastQuotedLoyaltyPoints, 0);
      expect(checkout.payableCentimes, 1000000);
    });
  });

  group('discount code (audit G-127)', () {
    test('an accepted code is sent with the price and the order', () async {
      await checkout.prepare();
      await checkout.applyDiscountCode('welcome10');

      expect(backend.lastQuotedDiscountCode, 'welcome10');
      expect(checkout.discount!.valid, isTrue);
      expect(checkout.quote!.codeDiscountCentimes, 85000);
      expect(checkout.payableCentimes, 1000000 - 85000);

      expect(await checkout.place(), isTrue);
      expect(backend.lastDiscountCode, 'welcome10');
      expect(backend.lastClientPayableCentimes, 1000000 - 85000);
      expect(backend.orders.single.totalCentimes, 1000000 - 85000);
    });

    test(
      'a refused code shows the API reason and is not sent with the order',
      () async {
        await checkout.prepare();
        await checkout.applyDiscountCode('NOPE');

        expect(checkout.discount!.valid, isFalse);
        expect(
          checkout.discount!.message,
          'That discount code does not exist.',
        );
        expect(checkout.payableCentimes, 1000000);

        expect(await checkout.place(), isTrue);
        expect(backend.lastDiscountCode, isNull);
      },
    );

    test('removing it prices the order without it, as another order', () async {
      await checkout.prepare();
      await checkout.applyDiscountCode('WELCOME10');
      final withCode = checkout.idempotencyKey;

      await checkout.removeDiscountCode();

      expect(backend.lastQuotedDiscountCode, isNull);
      expect(checkout.discount, isNull);
      expect(checkout.payableCentimes, 1000000);
      expect(checkout.idempotencyKey, isNot(withCode));
    });

    test(
      'a code used up after it was accepted asks the customer to look again',
      () async {
        await checkout.prepare();
        await checkout.applyDiscountCode('WELCOME10');
        backend.discountCodes = {};

        expect(await checkout.place(), isFalse);
        expect(checkout.stage, CheckoutStage.needsReview);
        expect(checkout.failure!.code, ApiErrorCode.discountCodeInvalid);
        expect(CartController.instance.items, isNotEmpty);
      },
    );

    test(
      'an amount to pay the server does not agree with is refused, not charged',
      () async {
        await checkout.prepare();
        await checkout.applyDiscountCode('WELCOME10');
        // The code got bigger between the price and the order.
        backend.discountCodes = {'WELCOME10': 100000};

        expect(await checkout.place(), isFalse);
        expect(checkout.stage, CheckoutStage.needsReview);
        expect(checkout.failure!.code, ApiErrorCode.priceChanged);
        expect(backend.orders, isEmpty);
      },
    );
  });

  group('paying a mobile-money order (tracker RM-21)', () {
    /// Place with M-Pesa, and the payment step checkout then shows.
    Future<OrderPayment> placeWithMpesa() async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();
      checkout.selectPaymentMethod('mpesa');
      expect(await checkout.place(), isTrue);
      expect(checkout.needsPayment, isTrue);

      return OrderPayment(
        session: session,
        order: checkout.order!,
        methodLabel: 'M-Pesa',
        pollInterval: Duration.zero,
      );
    }

    test('the order waits for its payment, which is asked from the phone once', () async {
      final payment = await placeWithMpesa();

      expect(payment.awaiting, isTrue);
      // The order exists: the basket has done its job.
      expect(CartController.instance.items, isEmpty);

      expect(await payment.pay('0890001234'), isTrue);

      expect(backend.startPaymentCalls, 1);
      expect(backend.lastPaymentPhone, '0890001234');
      expect(payment.confirmed, isTrue);
      expect(payment.awaiting, isFalse);

      // Nothing more is asked once it is paid.
      expect(await payment.pay('0890001234'), isTrue);
      expect(backend.startPaymentCalls, 1);
    });

    test('a declined payment says why and can be tried again as a new payment', () async {
      final payment = await placeWithMpesa();
      backend.nextPaymentOutcome = 'failed';

      expect(await payment.pay('0890001234'), isFalse);
      expect(payment.awaiting, isTrue);
      expect(payment.failure!.message, 'The payment was declined on the phone.');

      backend.nextPaymentOutcome = 'succeeded';
      expect(await payment.pay('0890001234'), isTrue);
      expect(backend.payments, hasLength(2));
      expect(backend.paymentsByKey, hasLength(2));
    });

    test('a lost answer is asked again with the same key, so nothing is charged twice', () async {
      final payment = await placeWithMpesa();
      backend.nextFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');

      expect(await payment.pay('0890001234'), isFalse);
      expect(await payment.pay('0890001234'), isTrue);

      expect(backend.payments, hasLength(1));
    });

    test('a number is needed to pay', () async {
      final payment = await placeWithMpesa();

      expect(await payment.pay('  '), isFalse);
      expect(backend.startPaymentCalls, 0);
      expect(payment.failure!.code, ApiErrorCode.validationFailed);
    });

    test('an order nobody paid for can be cancelled from checkout', () async {
      final payment = await placeWithMpesa();

      expect(await payment.cancel(), isTrue);

      expect(backend.calls, contains('cancelOrder'));
      expect(payment.cancelled, isTrue);
      expect(payment.awaiting, isFalse);
    });

    // Customer app audit P0 item 5: a countdown, and always a way out.
    test('with no answer from the phone the wait ends, and Check again waits for the same payment', () async {
      final placed = await placeWithMpesa();
      final payment = OrderPayment(
        session: session,
        order: placed.order,
        methodLabel: 'M-Pesa',
        pollInterval: Duration.zero,
        approvalWait: const Duration(milliseconds: 40),
      );
      backend.nextPaymentOutcome = 'pending';

      expect(await payment.pay('0890001234'), isFalse);

      expect(payment.isPaying, isFalse, reason: 'the buttons come back');
      expect(payment.timedOut, isTrue);
      expect(payment.secondsLeft, isNull);
      expect(payment.failure!.message, contains('No approval from your phone yet'));
      expect(payment.awaiting, isTrue);

      backend.nextPaymentOutcome = 'succeeded';
      expect(await payment.pay('0890001234'), isTrue);
      // The same payment, not a second charge.
      expect(backend.payments, hasLength(1));
      payment.dispose();
      placed.dispose();
    });

    test('the countdown shows while waiting, and the customer can stop and cancel', () async {
      final placed = await placeWithMpesa();
      final payment = OrderPayment(
        session: session,
        order: placed.order,
        methodLabel: 'M-Pesa',
        pollInterval: const Duration(milliseconds: 5),
        approvalWait: const Duration(minutes: 2),
      );
      backend.nextPaymentOutcome = 'pending';

      final paying = payment.pay('0890001234');
      await Future<void>.delayed(const Duration(milliseconds: 30));

      expect(payment.isPaying, isTrue);
      expect(payment.secondsLeft, inInclusiveRange(118, 120));

      // Cancel works while waiting: the wait stops first.
      expect(await payment.cancel(), isTrue);
      expect(await paying, isFalse);
      expect(payment.cancelled, isTrue);
      expect(backend.calls, contains('cancelOrder'));
      payment.dispose();
      placed.dispose();
    });

    test('paying another way cancels the unpaid order and brings the basket back', () async {
      final placed = await placeWithMpesa();
      expect(CartController.instance.items, isEmpty);

      expect(await placed.cancel(), isTrue);
      checkout.reopenAfterCancel();

      expect(CartController.instance.items, isNotEmpty);
      expect(checkout.order, isNull);
      expect(checkout.needsPayment, isFalse);

      // Cash this time.
      checkout.selectPaymentMethod('cash');
      await checkout.prepare();
      expect(await checkout.place(), isTrue);
      expect(checkout.needsPayment, isFalse);
      placed.dispose();
    });

    test('a cash order needs no payment', () async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();

      expect(await checkout.place(), isTrue);
      expect(checkout.needsPayment, isFalse);
    });

    test('an order points pay for in full needs no payment', () async {
      backend.loyaltyPoints = 100000;
      await checkout.loadPaymentOptions();
      await checkout.setFulfilment('pickup');
      await checkout.setUsePoints(true);
      checkout.selectPaymentMethod('mpesa');
      expect(checkout.payableCentimes, 0);

      expect(await checkout.place(), isTrue);
      expect(checkout.needsPayment, isFalse);
    });
  });
}
