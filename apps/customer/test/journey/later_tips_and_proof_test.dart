import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/orders/tip_payment.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Orders for later (tracker G-124), tips for drivers (tracker #54) and
/// leaving an order at the door (feature #41), as the API offers them.
///
/// Nothing here is decided by the app: the times, the tip choices and the
/// cap come from the API, and the amount to pay - tip included - is the
/// API's, sent back with the order.
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CheckoutController checkout;

  const slotJson = {
    'enabled': true,
    'days': [
      {
        'date': '2026-12-03',
        'slots': [
          {'starts_at': '2026-12-03T17:00:00+00:00', 'local_time': '18:00'},
          {'starts_at': '2026-12-03T17:15:00+00:00', 'local_time': '18:15'},
        ],
      },
      {'date': '2026-12-04', 'slots': <Map<String, Object>>[]},
    ],
  };

  const tips = TipOptions(enabled: true, currency: 'CDF', presets: [50000, 100000, 200000], maxCentimes: 5000000);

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

  group('what the API sends', () {
    test('slots are read by day, and a day without slots is left out', () {
      final slots = DeliverySlots.fromJson(slotJson);

      expect(slots.offered, isTrue);
      expect(slots.days, hasLength(1));
      expect(slots.days.single.slots.map((s) => s.localTime), ['18:00', '18:15']);
      expect(slots.byStart('2026-12-03T17:15:00+00:00')?.localTime, '18:15');
      expect(slots.byStart('2026-12-03T19:00:00+00:00'), isNull);
      expect(DeliverySlots.fromJson(const {'enabled': false, 'days': []}).offered, isFalse);
    });

    test('an order carries its time, its tip and the photo of the door', () {
      final order = CustomerOrder.fromJson({
        'id': 'o-1',
        'reference': 'TL-1',
        'status': 'delivered',
        'is_active': false,
        'total_centimes': 1000000,
        'item_count': 1,
        'scheduled_for': '2026-12-03T17:00:00+00:00',
        'is_scheduled': false,
        'tip_centimes': 0,
        'amount_due_centimes': 1000000,
        'tip': {
          'amount_centimes': 0,
          'source': null,
          'can_add_until': DateTime.now().toUtc().add(const Duration(hours: 3)).toIso8601String(),
          'options': {'enabled': true, 'currency': 'CDF', 'presets': [50000], 'max_centimes': 5000000},
        },
        'leave_at_door': true,
        'proof_of_delivery': {'left_at_door': true, 'photo_url': 'https://api.test/files/x?signature=y'},
      });

      expect(order.scheduledFor, isNotNull);
      expect(order.amountDue, 1000000);
      expect(order.canTipAt(DateTime.now()), isTrue);
      expect(order.canTipAt(DateTime.now().add(const Duration(hours: 4))), isFalse);
      expect(order.leftAtDoor, isTrue);
      expect(order.proofPhotoUrl, contains('signature'));
    });

    test('the active order names the other orders on their way, and carries its currency', () {
      final order = CustomerOrder.fromJson(const {
        'id': 'o-3',
        'status': 'placed',
        'currency': 'USD',
        'also_active': [
          {'id': 'o-4', 'reference': 'TL-4'},
          {'id': '', 'reference': 'ignored'},
        ],
      });

      expect(order.currency, 'USD');
      expect(order.alsoActive.map((r) => r.reference), ['TL-4']);
      expect(CustomerOrder.fromJson(const {'id': 'o-5'}).alsoActive, isEmpty);
    });

    test('an order for later from an older API is recognised by its status', () {
      final order = CustomerOrder.fromJson(const {'id': 'o-2', 'status': 'scheduled'});

      expect(order.isScheduled, isTrue);
      expect(order.amountDue, 0);
      expect(order.canTipAt(DateTime.now()), isFalse);
    });
  });

  group('ordering for later (G-124)', () {
    test('no time for later is offered when the API offers none', () async {
      await checkout.loadSlots();

      expect(checkout.slots.offered, isFalse);
      expect(checkout.isScheduled, isFalse);
    });

    test('the time chosen is priced and placed with the order, which waits as scheduled', () async {
      backend.slots = DeliverySlots.fromJson(slotJson);
      await checkout.loadSlots();
      await checkout.prepare();

      await checkout.scheduleFor('2026-12-03T17:00:00+00:00');

      expect(checkout.scheduledSlot?.localTime, '18:00');
      expect(backend.lastQuotedScheduledFor, '2026-12-03T17:00:00+00:00');
      expect(checkout.stage, CheckoutStage.ready);

      expect(await checkout.place(), isTrue);
      expect(backend.lastScheduledFor, '2026-12-03T17:00:00+00:00');
      expect(checkout.order?.isScheduled, isTrue);
      // Not on its way: it is not the order the app tracks.
      expect(session.activeOrder, isNull);
    });

    test('a time the API no longer offers cannot be chosen', () async {
      backend.slots = DeliverySlots.fromJson(slotJson);
      await checkout.loadSlots();
      await checkout.scheduleFor('2026-12-05T10:00:00+00:00');

      expect(checkout.isScheduled, isFalse);
    });

    test('a time that can no longer be booked is a review, not an order', () async {
      backend.slots = DeliverySlots.fromJson(slotJson);
      await checkout.loadSlots();
      // The branch closed meanwhile: the API says the time cannot be booked.
      backend.cartAnswer = (lines) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 850000,
            deliveryFeeCentimes: 150000,
            totalCentimes: 1000000,
            changes: [],
            orderable: true,
            deliveryFeeBasis: '',
            schedule: ScheduleCheck(
              scheduledFor: '2026-12-03T17:00:00+00:00',
              bookable: false,
              reason: 'branch_closed',
              message: 'The restaurant is closed at that time. Choose another time.',
            ),
          );

      await checkout.scheduleFor('2026-12-03T17:00:00+00:00');

      expect(checkout.stage, CheckoutStage.needsReview);
      expect(checkout.failure?.code, ApiErrorCode.slotUnavailable);
      expect(checkout.failure?.message, contains('closed at that time'));
      expect(await checkout.place(), isFalse);
      expect(backend.placeOrderCalls, 0);
    });

    test('changing to pickup asks for the times again', () async {
      backend.slots = DeliverySlots.fromJson(slotJson);
      await checkout.loadSlots();
      await checkout.scheduleFor('2026-12-03T17:00:00+00:00');

      await checkout.setFulfilment('pickup');

      expect(checkout.isScheduled, isFalse);
      expect(checkout.slots.offered, isFalse);
    });
  });

  group('tips for the driver (#54)', () {
    test('no tip is offered by an API without tips', () async {
      await checkout.prepare();

      expect(checkout.tipsOffered, isFalse);
    });

    test('a tip is added to the amount to pay and placed with the order', () async {
      backend.tipOptions = tips;
      await checkout.prepare();
      expect(checkout.tipsOffered, isTrue);

      await checkout.setTip(100000);

      expect(backend.lastQuotedTipCentimes, 100000);
      expect(checkout.quote?.tipCentimes, 100000);
      expect(checkout.payableCentimes, checkout.quote!.totalCentimes + 100000);

      expect(await checkout.place(), isTrue);
      expect(backend.lastTipCentimes, 100000);
      expect(backend.lastClientPayableCentimes, checkout.order!.totalCentimes + 100000);
      expect(checkout.order?.amountDue, checkout.order!.totalCentimes + 100000);
    });

    test('a tip above the cap is brought down to it', () async {
      backend.tipOptions = const TipOptions(enabled: true, currency: 'CDF', presets: [50000], maxCentimes: 200000);
      await checkout.prepare();

      await checkout.setTip(900000);

      expect(checkout.tipCentimes, 200000);
    });

    test('a pickup has no driver to tip', () async {
      backend.tipOptions = tips;
      await checkout.prepare();
      await checkout.setTip(50000);

      await checkout.setFulfilment('pickup');

      expect(checkout.tipCentimes, 0);
      expect(checkout.tipsOffered, isFalse);
    });

    test('after delivery, a tip is paid by mobile money and confirmed', () async {
      final order = CustomerOrder(
        id: 'order-9',
        reference: 'TL-9',
        status: 'delivered',
        isActive: false,
        totalCentimes: 1000000,
        itemCount: 1,
        tipCanAddUntil: DateTime.now().add(const Duration(hours: 5)),
        tipOptions: tips,
      );
      final payment = TipPayment(session: session, order: order, pollInterval: Duration.zero);

      expect(await payment.pay(amountCentimes: 100000, method: 'mpesa', phone: ''), isFalse);
      expect(payment.failure, isNotNull);

      expect(await payment.pay(amountCentimes: 100000, method: 'mpesa', phone: '0810001234'), isTrue);
      expect(backend.tipPayments.single.amountCentimes, 100000);
      expect(backend.lastTipMethod, 'mpesa');
      payment.dispose();
    });

    test('after delivery, more than the cap is refused before anything is asked', () async {
      const order = CustomerOrder(
        id: 'order-9',
        reference: 'TL-9',
        status: 'delivered',
        isActive: false,
        totalCentimes: 1000000,
        itemCount: 1,
        tipOptions: tips,
      );
      final payment = TipPayment(session: session, order: order, pollInterval: Duration.zero);

      expect(await payment.pay(amountCentimes: 6000000, method: 'mpesa', phone: '0810001234'), isFalse);
      expect(backend.tipPayments, isEmpty);
      payment.dispose();
    });
  });

  group('left at the door (#41)', () {
    test('is offered only for an order paid online, and goes with it', () async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();

      expect(checkout.canLeaveAtDoor, isFalse, reason: 'cash has to be handed over');
      checkout.setLeaveAtDoor(true);
      expect(checkout.leaveAtDoor, isFalse);

      checkout.selectPaymentMethod('mpesa');
      expect(checkout.canLeaveAtDoor, isTrue);
      expect(checkout.leaveAtDoor, isTrue);

      expect(await checkout.place(), isTrue);
      expect(backend.lastLeaveAtDoor, isTrue);
    });

    test('a cash order never asks for it', () async {
      await checkout.loadPaymentOptions();
      await checkout.prepare();
      checkout.setLeaveAtDoor(true);

      expect(await checkout.place(), isTrue);
      expect(backend.lastLeaveAtDoor, isFalse);
    });
  });
}
