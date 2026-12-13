import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';
import 'support/recording_surface.dart';

CustomerOrder order(String status, {String id = 'order-1'}) => CustomerOrder(
  id: id,
  reference: 'TL-1000',
  status: status,
  isActive: status != 'delivered' && status != 'cancelled',
  restaurant: 'Burger Palace',
  branch: 'Gombe',
  itemCount: 2,
  totalCentimes: 1500000,
  placedAt: DateTime(2026, 12, 10, 12),
);

OrderTracking tracking(String status, {String? stage, String? driver, DateTime? eta}) => OrderTracking(
  orderId: 'order-1',
  reference: 'TL-1000',
  status: status,
  isActive: status != 'delivered' && status != 'cancelled',
  pollAfterSeconds: 5,
  stage: stage,
  stageLabel: stage == null ? null : 'On the way',
  driverFirstName: driver,
  dropoffEtaAt: eta,
);

/// The lock-screen order card follows the real order (tracker CA-10).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  final now = DateTime(2026, 12, 10, 12, 30);

  group('what the card says', () {
    test("the tracking screen's words, the backend's estimate and driver", () {
      final eta = DateTime(2026, 12, 10, 12, 45);
      final content = LiveOrderCard.contentFor(
        order('picked_up'),
        tracking('picked_up', stage: 'toCustomer', driver: 'Papy', eta: eta),
        now: now,
      )!;

      expect(content.restaurantName, 'Burger Palace');
      expect(content.headline, 'On the way');
      // The order card's sentence and window (12:40 - 12:55 for 12:45).
      expect(content.sentence, 'Your order is on its way');
      expect(content.etaWindow, contains('12:40'));
      expect(content.etaWindow, contains('12:55'));
      expect(content.etaFrom!.toLocal(), DateTime(2026, 12, 10, 12, 40));
      expect(content.etaTo!.toLocal(), DateTime(2026, 12, 10, 12, 55));
      expect(content.driverName, 'Papy');
      expect(content.onTime, isTrue);
      // The third part of the bar, half filled.
      expect((content.step, content.stepFraction), (2, 0.5));
      expect(content.progress, greaterThan(0.5));
    });

    test('says nothing it was not told: no estimate, no driver, no "on time"', () {
      final content = LiveOrderCard.contentFor(order('accepted'), null, now: now)!;

      expect(content.headline, TrackingController.orderStatusLabel(order('accepted'), null));
      expect(content.etaWindow, isEmpty);
      expect(content.etaFrom, isNull);
      expect(content.driverName, isEmpty);
      expect(content.onTime, isNull);
      // Accepted, not yet being prepared (staging report P9).
      expect(content.sentence, 'Burger Palace has accepted your order');
    });

    test('late only once the arrival window has passed, as the server says', () {
      // Window 12:20 - 12:35 for 12:28: still on time at 12:30.
      final onTime = LiveOrderCard.contentFor(order('picked_up'), tracking('picked_up', eta: DateTime(2026, 12, 10, 12, 28)), now: now)!;
      expect(onTime.onTime, isTrue);

      // Window 12:05 - 12:20 for 12:12: late at 12:30.
      final eta = DateTime(2026, 12, 10, 12, 12);
      final content = LiveOrderCard.contentFor(order('picked_up'), tracking('picked_up', eta: eta), now: now)!;
      expect(content.onTime, isFalse);
    });

    test('moves forward with the order', () {
      final placed = LiveOrderCard.contentFor(order('placed'), null, now: now)!;
      final ready = LiveOrderCard.contentFor(order('ready'), null, now: now)!;
      final arrived = LiveOrderCard.contentFor(order('picked_up'), tracking('picked_up', stage: 'arrived'), now: now)!;

      expect(placed.progress, lessThan(ready.progress));
      expect(ready.progress, lessThan(arrived.progress));
    });

    test('a finished order has no card', () {
      expect(LiveOrderCard.contentFor(order('delivered'), null, now: now), isNull);
      expect(LiveOrderCard.contentFor(order('picked_up'), tracking('cancelled'), now: now), isNull);
    });
  });

  group('keeping the card in step', () {
    late RecordingSurface surface;
    late LiveOrderCard card;

    setUp(() {
      surface = RecordingSurface();
      card = LiveOrderCard(surface: surface, clock: () => now);
    });

    test('shows the order, asks permission once, buzzes only when the stage changes', () async {
      await card.show(order('accepted'), null);
      await card.show(order('accepted'), null);
      await card.show(order('preparing'), null);

      expect(surface.permissionAsks, 1);
      expect(surface.updates.map((u) => u['alert']), [true, false, true]);
      expect(card.shownOrderId, 'order-1');
    });

    test('is removed when the order is delivered or cancelled', () async {
      await card.show(order('picked_up'), tracking('picked_up', stage: 'toCustomer', driver: 'Papy'));
      await card.show(order('delivered'), tracking('delivered'));

      expect(surface.clears, 1);
      expect(card.shownOrderId, isNull);

      // Nothing on the card: nothing to remove again.
      await card.clear();
      expect(surface.clears, 1);
    });
  });

  group('driven by the tracking screen', () {
    late FakeBackend backend;
    late CustomerSession session;
    late RecordingSurface surface;
    late TrackingController controller;

    setUp(() async {
      backend = FakeBackend();
      session = await signedInSession(backend);
      CartController.instance.clear();
      await session.ordering.placeOrder(
        branchId: 'branch-burger',
        addressId: 'address-1',
        lines: const [CartLineRequest(itemId: 'item-burger', quantity: 1)],
        idempotencyKey: 'seed',
      );
      surface = RecordingSurface();
      controller = TrackingController(
        session: session,
        observeLifecycle: false,
        card: LiveOrderCard(surface: surface),
      );
    });

    tearDown(() {
      controller.dispose();
      teardownFakeBackend();
    });

    test('every answer updates the card, and the end of the order removes it', () async {
      await controller.start();

      expect(surface.updates, isNotEmpty);
      expect(surface.updates.last['driver'], 'Papy');
      expect(surface.updates.last['headline'], controller.statusLabel);

      backend.finishOrder('delivered');
      await controller.refresh();

      expect(surface.clears, 1);
    });
  });
}
