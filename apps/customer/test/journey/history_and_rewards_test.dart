import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/orders_controller.dart';
import 'package:customer/features/rewards/rewards_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// History, receipts and points, all from the backend.
///
/// The app used to ship three seeded past orders and a balance of 12,450
/// points, which every install displayed as though it belonged to whoever was
/// holding the phone. Points were also added at checkout, so a balance could
/// disagree with the ledger meant to explain it - and an order cancelled
/// afterwards left the points behind.
void main() {
  late FakeBackend backend;
  late CustomerSession session;

  Future<void> placeAnOrder() async {
    await session.ordering.placeOrder(
      branchId: 'branch-burger',
      addressId: 'address-1',
      lines: const [CartLineRequest(itemId: 'item-burger', quantity: 2)],
      idempotencyKey: 'key-${backend.orders.length}',
    );
  }

  setUp(() {
    backend = FakeBackend();
  });

  tearDown(teardownFakeBackend);

  group('a guest', () {
    test('has no history and no points - not an empty account', () async {
      session = installFakeBackend(backend);
      await session.bootstrap();

      final orders = OrdersController(session: session);
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      await orders.load();
      await rewards.load();

      expect(orders.isGuest, isTrue);
      expect(orders.orders, isEmpty);
      expect(rewards.isGuest, isTrue);
      // Null, not zero: a zero reads as an account that lost its points.
      expect(rewards.balance, isNull);
      expect(rewards.entries, isEmpty);

      // And nothing was asked of the backend on a guest's behalf.
      expect(backend.calls, isNot(contains('history')));
      expect(backend.calls, isNot(contains('loyaltyBalance')));
    });
  });

  group('loading from a screen', () {
    test('neither controller notifies its listeners mid-build', () async {
      /*
       * The screens ask for this from initState, which runs inside build. A
       * listener told to rebuild during build throws - which is how this was
       * found, twice, on a simulator against the live backend.
       */
      session = await signedInSession(backend);

      final orders = OrdersController(session: session);
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      var ordersNotifiedSynchronously = false;
      var rewardsNotifiedSynchronously = false;
      var inBuild = true;

      orders.addListener(() {
        if (inBuild) ordersNotifiedSynchronously = true;
      });
      rewards.addListener(() {
        if (inBuild) rewardsNotifiedSynchronously = true;
      });

      final pending = [orders.load(), rewards.load()];
      inBuild = false;

      expect(ordersNotifiedSynchronously, isFalse, reason: 'OrdersController');
      expect(rewardsNotifiedSynchronously, isFalse, reason: 'RewardsController');

      await Future.wait(pending);
    });

    test('a guest load does not notify mid-build either', () async {
      session = installFakeBackend(backend);
      await session.bootstrap();

      final orders = OrdersController(session: session);
      var notified = false;
      var inBuild = true;

      orders.addListener(() {
        if (inBuild) notified = true;
      });

      final pending = orders.load();
      inBuild = false;

      expect(notified, isFalse);
      await pending;
    });
  });

  group('history', () {
    setUp(() async {
      session = await signedInSession(backend);
      await placeAnOrder();
    });

    test('comes from the backend, with the server reference', () async {
      final orders = OrdersController(session: session);

      await orders.load();

      expect(orders.orders, hasLength(1));
      expect(orders.orders.single.reference, backend.orders.single.reference);
      expect(backend.calls, contains('history'));
    });

    test('separates what is on its way from what is done', () async {
      final orders = OrdersController(session: session);
      await orders.load();

      expect(orders.active, hasLength(1));
      expect(orders.past, isEmpty);
    });

    test('a receipt renders the snapshot, so later menu edits cannot rewrite '
        'it', () async {
      final orders = OrdersController(session: session);
      await orders.load();

      final receipt = await orders.receipt(backend.orders.single.id);

      expect(receipt!.items.single.name, 'Cheese Burger EK');
      expect(receipt.items.single.unitPriceCentimes, 850000);

      // The restaurant renames the dish and puts the price up.
      backend.menuItems = [
        const MenuItemDtoStub(),
        FakeBackend.fries,
      ];

      final again = await orders.receipt(backend.orders.single.id);

      // The receipt is the snapshot the server took, not a join to the live
      // menu.
      expect(again!.items.single.name, 'Cheese Burger EK');
      expect(again.items.single.unitPriceCentimes, 850000);
    });

    test('a page is not shown twice when an order arrives mid-scroll',
        () async {
      final orders = OrdersController(session: session);
      await orders.load();
      await orders.load(reset: false);

      expect(orders.orders, hasLength(1));
    });

    test('a failure is reported rather than shown as an empty history',
        () async {
      final orders = OrdersController(session: session);

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );

      await orders.load();

      expect(orders.failure!.code, ApiErrorCode.network);
      expect(orders.orders, isEmpty);
    });
  });

  group('points', () {
    setUp(() async {
      session = await signedInSession(backend);
    });

    test('are whatever the backend says, and nothing is added locally',
        () async {
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      await rewards.load();
      expect(rewards.balance!.points, 0);

      await placeAnOrder();
      await rewards.load();

      // Placing an order earns nothing. The backend awards on delivery.
      expect(rewards.balance!.points, 0);
      expect(rewards.entries, isEmpty);
    });

    test('appear once the backend has confirmed a delivery', () async {
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      await placeAnOrder();
      await rewards.load();
      expect(rewards.balance!.points, 0);

      // The server awards them; the app asks again.
      backend.loyaltyPoints = 17;
      await rewards.refreshAfterDelivery();

      expect(rewards.balance!.points, 17);
      expect(rewards.entries.single.reason, 'earned');
      expect(rewards.entries.single.isCredit, isTrue);
    });

    test('signing out leaves nothing of the previous balance', () async {
      final rewards = RewardsController(session: session);
      addTearDown(rewards.dispose);

      backend.loyaltyPoints = 500;
      await rewards.load();
      expect(rewards.balance!.points, 500);

      await session.logout();

      // Nothing of theirs is visible to whoever picks up the phone next.
      expect(rewards.balance, isNull);
      expect(rewards.entries, isEmpty);
    });
  });
}

/// The burger, renamed and repriced, to prove a receipt does not follow.
class MenuItemDtoStub extends MenuItemDto {
  const MenuItemDtoStub()
      : super(
          id: 'item-burger',
          name: 'Le Cheese Burger EK Deluxe',
          priceCentimes: 9900000,
          available: true,
          modifierGroups: const [],
        );
}
