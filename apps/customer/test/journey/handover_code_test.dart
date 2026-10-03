import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/orders_controller.dart';
import 'package:customer/features/rewards/rewards_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// The code the customer reads out at the door, as the app handles it.
///
/// The backend tests prove the endpoint's rules. These prove the app's side:
/// it never manufactures a code, it shows an honest waiting state before there
/// is a delivery, it keeps the code only in memory, and a restart gets a fresh
/// one rather than remembering the old.
void main() {
  late FakeBackend backend;
  late CustomerSession session;

  Future<void> placeAnOrder() async {
    await session.ordering.placeOrder(
      branchId: 'branch-burger',
      addressId: 'address-1',
      lines: const [CartLineRequest(itemId: 'item-burger', quantity: 1)],
      idempotencyKey: 'key-${backend.orders.length}',
    );
  }

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);
    await placeAnOrder();
  });

  tearDown(teardownFakeBackend);

  test('no code before a driver has the order', () async {
    backend.deliveryStage = 'toRestaurant';

    final availability =
        await session.ordering.handoverCodeAvailability(backend.orders.single.id);

    expect(availability.valueOrNull!.available, isFalse);
    // An honest waiting state, in the backend's words.
    expect(availability.valueOrNull!.reason, isNotNull);

    final issued = await session.ordering.issueHandoverCode(backend.orders.single.id);

    expect(issued.failureOrNull!.code, ApiErrorCode.invalidStageTransition);
    // And nothing was manufactured locally to fill the gap.
    expect(backend.issuedHandoverCodes, isEmpty);
  });

  test('a code arrives once the driver is carrying it', () async {
    backend.deliveryStage = 'toCustomer';

    final issued = await session.ordering.issueHandoverCode(backend.orders.single.id);

    expect(issued.valueOrNull!.code, isNotEmpty);
    expect(issued.valueOrNull!.expiresAt, isNotNull);
  });

  test('asking again rotates it, and the app holds only the newest', () async {
    backend.deliveryStage = 'arrived';

    final first = (await session.ordering
            .issueHandoverCode(backend.orders.single.id))
        .valueOrNull!
        .code;

    final second = (await session.ordering
            .issueHandoverCode(backend.orders.single.id))
        .valueOrNull!
        .code;

    expect(second, isNot(first));
    expect(backend.issuedHandoverCodes.last, second);
  });

  test('a restart asks for a new code rather than remembering one', () async {
    backend.deliveryStage = 'arrived';

    final before = (await session.ordering
            .issueHandoverCode(backend.orders.single.id))
        .valueOrNull!
        .code;

    // The app restarts: a new session, a new tracking controller, and nothing
    // carried over. The code was never written anywhere to carry.
    final restarted = installFakeBackend(backend, signedIn: true);
    await restarted.bootstrap();

    final tracking = TrackingController(session: restarted, observeLifecycle: false);
    addTearDown(tracking.dispose);
    await tracking.start();

    final after = (await restarted.ordering
            .issueHandoverCode(backend.orders.single.id))
        .valueOrNull!
        .code;

    expect(after, isNot(before), reason: 'the restart should rotate, not restore');
    expect(after, isNotEmpty);
  });

  test('the code never reaches the tracking payload', () async {
    backend.deliveryStage = 'arrived';

    final code = (await session.ordering
            .issueHandoverCode(backend.orders.single.id))
        .valueOrNull!
        .code;

    final tracking =
        (await session.ordering.tracking(backend.orders.single.id)).valueOrNull!;

    // The driver's app reads tracking-shaped data. The code must not be in it.
    expect(tracking.stageLabel, isNotNull);
    expect(tracking.driverContact, isNull);
    expect(
      [tracking.stageLabel, tracking.driverFirstName, tracking.reference].join(' '),
      isNot(contains(code)),
    );
  });

  group('after a delivery', () {
    test('history and points both refresh from the backend', () async {
      final orders = OrdersController(session: session);
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      await orders.load();
      await rewards.load();

      expect(orders.active, hasLength(1));
      expect(rewards.balance!.points, 0);

      // The backend confirms the delivery and awards the points.
      backend.orderStatus = 'delivered';
      backend.trackingActive = false;
      backend.orders[0] = CustomerOrder(
        id: backend.orders.single.id,
        reference: backend.orders.single.reference,
        status: 'delivered',
        isActive: false,
        itemCount: backend.orders.single.itemCount,
        totalCentimes: backend.orders.single.totalCentimes,
      );
      backend.loyaltyPoints = 10;

      await orders.load();
      await rewards.refreshAfterDelivery();

      expect(orders.active, isEmpty);
      expect(orders.past, hasLength(1));
      // Awarded by the server, read by the app. Never added locally.
      expect(rewards.balance!.points, 10);
    });
  });
}
