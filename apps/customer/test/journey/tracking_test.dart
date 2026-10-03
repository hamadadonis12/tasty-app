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

  group('starting', () {
    test('restores the active order from the backend, not from the device',
        () async {
      await tracking.start();

      expect(tracking.hasOrder, isTrue);
      expect(tracking.order!.reference, isNotEmpty);
      // Restored by asking, which is what makes it survive a restart.
      expect(backend.calls, contains('activeOrder'));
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
}

/// A cart line stub, so the test can seed an order without a menu.
class CartLineRequestStub extends CartLineRequest {
  const CartLineRequestStub() : super(itemId: 'item-burger', quantity: 1);
}
