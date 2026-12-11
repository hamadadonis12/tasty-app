import 'package:customer/api/api_error.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Following an order, without guessing.
///
/// The screen this replaces advanced its own stages on a timer, rotated
/// through invented driver names and counted down an ETA it made up. A
/// customer could be told their food was arriving while it sat on a counter.
/// Everything here comes from the backend, and where the backend says nothing,
/// the app says nothing.
void main() {
  // The lifecycle test registers a real observer.
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;
  late CustomerSession session;
  late TrackingController tracking;

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);

    // An order to follow.
    CartController.instance.clear();
    await session.ordering.placeOrder(
      branchId: 'branch-burger',
      addressId: 'address-1',
      lines: const [CartLineRequestStub()],
      idempotencyKey: 'seed',
    );

    tracking = TrackingController(session: session, observeLifecycle: false);
  });

  tearDown(() {
    tracking.dispose();
    teardownFakeBackend();
  });

  group('cancelling before the restaurant accepts (audit CA-11)', () {
    test('a placed order can be cancelled and is no longer followed', () async {
      await tracking.start();
      final order = tracking.order!;

      final result = await session.ordering.cancelOrder(order.id, idempotencyKey: 'cancel-1');

      expect(result.isSuccess, isTrue);
      expect(result.valueOrNull!.status, 'cancelled');
      expect(backend.calls, contains('cancelOrder'));

      final active = await session.ordering.activeOrder();
      expect(active.valueOrNull, isNull);
    });
  });

  group('starting', () {
    test('restores the active order from the backend, not from the device',
        () async {
      await tracking.start();

      expect(tracking.hasOrder, isTrue);
      expect(tracking.order!.reference, isNotEmpty);
      // Restored by asking, which is what makes it survive a restart.
      expect(backend.calls, contains('activeOrders'));
      expect(backend.calls, contains('tracking'));
    });

    test('asks the backend immediately rather than waiting out an interval',
        () async {
      await tracking.start();

      expect(tracking.tracking, isNotNull);
      expect(tracking.updatedAt, isNotNull);
    });

    test('with no order there is nothing to follow and no polling', () async {
      backend.orders.clear();

      await tracking.start();

      expect(tracking.hasOrder, isFalse);
      expect(tracking.isPolling, isFalse);
    });
  });

  group('what it shows', () {
    test('the stage label is the backend’s words', () async {
      await tracking.start();

      expect(tracking.statusLabel, 'On the way');
    });

    test('a driver position appears only while the backend sends one',
        () async {
      await tracking.start();
      expect(tracking.driverPosition, isNotNull);

      // The driver's phone stops reporting.
      backend.trackingDriverLat = null;
      backend.trackingDriverLng = null;
      await tracking.refresh();

      // No marker. One left behind is a claim that somebody is still standing
      // there.
      expect(tracking.driverPosition, isNull);
      expect(tracking.driverFirstName, isNotNull);
    });

    test('driver identity disappears when the backend stops returning it',
        () async {
      await tracking.start();
      expect(tracking.driverFirstName, 'Papy');

      // Reassigned: there is no driver on this delivery right now.
      backend.trackingDriverFirstName = null;
      backend.trackingDriverLat = null;
      backend.trackingDriverLng = null;
      await tracking.refresh();

      expect(tracking.driverFirstName, isNull);
      expect(tracking.driverPosition, isNull);
    });

    test('there is no ETA unless the backend gave one', () async {
      await tracking.start();

      // The fake sends none, and none is invented.
      expect(tracking.arrivingAt, isNull);
    });

    test('a failed poll keeps the last confirmed state rather than inventing '
        'movement', () async {
      await tracking.start();

      final before = tracking.driverPosition;
      final stampBefore = tracking.updatedAt;

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );
      await tracking.refresh();

      // Silence is not news. The marker stays where the backend last put it,
      // the failure is surfaced, and the timestamp does not advance.
      expect(tracking.driverPosition, before);
      expect(tracking.failure!.code, ApiErrorCode.network);
      expect(tracking.updatedAt, stampBefore);
    });

    test('a recovered poll clears the failure', () async {
      await tracking.start();

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );
      await tracking.refresh();
      expect(tracking.failure, isNotNull);

      await tracking.refresh();
      expect(tracking.failure, isNull);
    });
  });

  group('polling', () {
    test('runs at the interval the backend asks for', () async {
      backend.pollAfterSeconds = 3;

      await tracking.start();
      expect(tracking.isPolling, isTrue);

      final before = backend.calls.where((c) => c == 'tracking').length;

      await Future<void>.delayed(const Duration(milliseconds: 3200));

      // One more poll, on the server's schedule rather than one the app chose.
      expect(backend.calls.where((c) => c == 'tracking').length, before + 1);
    });

    test('stops once the order is finished', () async {
      await tracking.start();
      expect(tracking.isPolling, isTrue);

      backend.orderStatus = 'delivered';
      backend.trackingActive = false;
      await tracking.refresh();

      expect(tracking.isPolling, isFalse);
    });

    test('pauses when the app goes away and refreshes the moment it is back',
        () async {
      final lifecycle = TrackingController(session: session);
      addTearDown(lifecycle.dispose);

      await lifecycle.start();
      expect(lifecycle.isPolling, isTrue);

      lifecycle.didChangeAppLifecycleState(AppLifecycleState.paused);

      // Polling a map nobody can see spends a customer's battery and data.
      expect(lifecycle.isPolling, isFalse);

      final before = backend.calls.where((c) => c == 'tracking').length;
      lifecycle.didChangeAppLifecycleState(AppLifecycleState.resumed);
      await Future<void>.delayed(const Duration(milliseconds: 50));

      // Whatever happened while away is news: asked for at once, not after
      // the interval.
      expect(backend.calls.where((c) => c == 'tracking').length, before + 1);
      expect(lifecycle.isPolling, isTrue);
    });

    test('stops when the customer signs out', () async {
      await tracking.start();
      expect(tracking.isPolling, isTrue);

      await session.logout();

      expect(tracking.isPolling, isFalse);
      expect(tracking.hasOrder, isFalse);
    });

    test('stops on dispose', () async {
      final disposable = TrackingController(session: session, observeLifecycle: false);
      await disposable.start();
      expect(disposable.isPolling, isTrue);

      disposable.dispose();

      expect(disposable.isPolling, isFalse);
    });
  });

  /// What happens when an order finishes.
  ///
  /// The bug this guards against: tracking noticed the status had changed,
  /// fired a refresh of the *active* order without waiting, and stopped
  /// polling. By then the order was no longer active, so that call returned
  /// null - and the screen was left showing "on the way" beside a delivery
  /// that had finished.
  test('a cancelled order never shows a moving delivery (NF-088)', () async {
    backend.trackingDriverFirstName = 'Patrick';
    backend.orderStatus = 'cancelled';
    await tracking.start();
    await tracking.refresh();

    expect(tracking.statusLabel, 'Cancelled');
  });

  group('finishing', () {
    test('delivered replaces the stale active order and keeps the receipt',
        () async {
      await tracking.start();
      expect(tracking.order!.status, 'placed');

      backend.finishOrder('delivered', awardPoints: 12);
      await tracking.refresh();

      // The order was re-read by id and awaited, so the screen is not showing
      // a stale status.
      expect(tracking.order!.status, 'delivered');
      expect(tracking.statusLabel, 'Delivered');

      // The receipt is still there even though the active-order endpoint now
      // answers null.
      expect(tracking.hasOrder, isTrue);
      expect(tracking.order!.reference, isNotEmpty);
      expect(session.activeOrder, isNull);
    });

    test('polling stops, and resuming the app cannot restart it', () async {
      final lifecycle = TrackingController(session: session);
      addTearDown(lifecycle.dispose);

      await lifecycle.start();
      expect(lifecycle.isPolling, isTrue);

      backend.finishOrder('delivered');
      await lifecycle.refresh();

      expect(lifecycle.isPolling, isFalse);

      final before = backend.calls.where((c) => c == 'tracking').length;
      lifecycle.didChangeAppLifecycleState(AppLifecycleState.paused);
      lifecycle.didChangeAppLifecycleState(AppLifecycleState.resumed);
      await Future<void>.delayed(const Duration(milliseconds: 60));

      // There is nothing left to learn about a finished order.
      expect(lifecycle.isPolling, isFalse);
      expect(backend.calls.where((c) => c == 'tracking').length, before);
    });

    test('the driver and the handover code disappear', () async {
      await tracking.start();
      expect(tracking.driverFirstName, isNotNull);
      expect(tracking.handoverCodeIsValid, isTrue);

      backend.finishOrder('delivered');
      await tracking.refresh();

      expect(tracking.driverFirstName, isNull);
      expect(tracking.driverPosition, isNull);
      expect(tracking.driverContact, isNull);
      // The code opened a delivery that has already happened.
      expect(tracking.handoverCodeIsValid, isFalse);
    });

    test('delivery refreshes points and history, exactly once', () async {
      var delivered = 0;
      var cancelled = 0;

      final controller = TrackingController(
        session: session,
        observeLifecycle: false,
        onDelivered: () async => delivered++,
        onCancelled: () async => cancelled++,
      );
      addTearDown(controller.dispose);

      await controller.start();
      backend.finishOrder('delivered', awardPoints: 12);
      await controller.refresh();

      expect(delivered, 1);
      expect(cancelled, 0);

      // A further poll must not re-award anything.
      await controller.refresh();
      expect(delivered, 1);
    });

    test('cancellation refreshes history and earns nothing', () async {
      var delivered = 0;
      var cancelled = 0;

      final controller = TrackingController(
        session: session,
        observeLifecycle: false,
        onDelivered: () async => delivered++,
        onCancelled: () async => cancelled++,
      );
      addTearDown(controller.dispose);

      await controller.start();
      backend.finishOrder('cancelled');
      await controller.refresh();

      expect(controller.order!.status, 'cancelled');
      expect(cancelled, 1);
      // A cancelled order must not earn anything.
      expect(delivered, 0);
      expect(backend.loyaltyPoints, 0);
    });

    test('the finished order is in history and Home has nothing active',
        () async {
      await tracking.start();

      backend.finishOrder('delivered', awardPoints: 12);
      await tracking.refresh();

      final history = await session.ordering.history();
      expect(history.valueOrNull!.items.single.status, 'delivered');

      // Home restores from the active order, which is correctly empty now.
      await session.refreshActiveOrder();
      expect(session.activeOrder, isNull);
    });

    test('a terminal state is never inferred locally', () async {
      await tracking.start();

      // The delivery stage says delivered but the order has not been
      // confirmed: nothing settles until the backend says so.
      backend.deliveryStage = 'handover';
      await tracking.refresh();

      expect(tracking.isFinished, isFalse);
      expect(tracking.isPolling, isTrue);
    });
  });
}

/// A cart line stub, so the test can seed an order without a menu.
class CartLineRequestStub extends CartLineRequest {
  const CartLineRequestStub() : super(itemId: 'item-burger', quantity: 1);
}
