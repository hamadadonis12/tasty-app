import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/services/customer_live_updates.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/services/live_socket.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/widgets.dart' show AppLifecycleState;
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';
import 'support/fake_live_connection.dart';
import 'support/recording_surface.dart';

/// The customer app listens for its own orders moving (tracker G-20): the
/// home screen's order, the tracking screen and the lock-screen card hear of
/// a change at once, and the timers carry on more slowly as a safety net.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;
  late CustomerSession session;
  late List<FakeConnection> connections;
  late List<String> asked;
  late RecordingSurface surface;
  late CustomerLiveUpdates live;
  Map<String, dynamic>? feed;

  const offered = {
    'channels': ['private-user.1', 'private-customer.7', 'private-branch.3'],
    'socket': {'key': 'live-key', 'path': '/app/live-key', 'url': null},
  };

  CustomerLiveUpdates build() => CustomerLiveUpdates(
    session: session,
    apiBaseUrl: 'http://127.0.0.1:8000/api/v1',
    observeLifecycle: false,
    card: LiveOrderCard(surface: surface),
    readFeed: () async => feed,
    authorise: (socketId, channel) async {
      asked.add(channel);
      return 'live-key:signature';
    },
    connect: (uri) async {
      final connection = FakeConnection();
      connections.add(connection);
      return connection;
    },
  );

  Future<FakeConnection> joined() async {
    live.attach();
    await settle();
    final connection = connections.single;
    connection.says('pusher:connection_established', {'socket_id': '1.2'});
    await settle();
    connection.says('pusher_internal:subscription_succeeded', const {}, 'private-customer.7');
    await settle();
    return connection;
  }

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
    connections = [];
    asked = [];
    surface = RecordingSurface();
    feed = offered;
    live = build();
  });

  tearDown(() {
    live.dispose();
    teardownFakeBackend();
  });

  test("a signed-in customer listens on their own channel only", () async {
    await joined();

    // Their orders' channel and their login's (support chat answers).
    expect(asked, ['private-user.1', 'private-customer.7']);
    expect(live.connected, isTrue);
  });

  test('an order moving reads it again and updates the lock-screen card', () async {
    final connection = await joined();
    final order = (await session.ordering.activeOrder()).valueOrNull!;
    final changes = <String?>[];
    final sub = live.orderChanges.listen(changes.add);
    backend.calls.clear();

    connection.says('order.changed', {'order_id': order.id, 'to': 'preparing', 'event_id': 'e-1'}, 'private-customer.7');
    await settle();

    expect(changes, [order.id]);
    expect(backend.calls, contains('activeOrders'));
    expect(backend.calls, contains('tracking'));
    expect(surface.updates, isNotEmpty);

    await sub.cancel();
  });

  test('the tracking screen checks at once, and less often while connected', () async {
    final connection = await joined();
    final tracking = TrackingController(session: session, observeLifecycle: false, live: live);
    addTearDown(tracking.dispose);
    await tracking.start();
    backend.calls.clear();

    connection.says('delivery.stage_changed', {'delivery_id': 'd-1', 'to': 'arrived', 'event_id': 'e-2'}, 'private-customer.7');
    await settle();

    // Once for the home screen's card, once for the screen itself.
    expect(backend.calls.where((call) => call == 'tracking').length, greaterThanOrEqualTo(2));
    expect(TrackingController.liveSeconds, greaterThan(backend.pollAfterSeconds));
  });

  test('no socket offered: nothing opens, and the screens keep checking as before', () async {
    feed = {'channels': const ['private-customer.7'], 'socket': null};
    live.attach();
    await settle();

    expect(connections, isEmpty);
    expect(live.connected, isFalse);
  });

  test('signing out closes the socket and removes the card', () async {
    final connection = await joined();

    await session.logout();
    await settle();

    expect(connection.closed, isTrue);
    expect(live.socket.state, LiveSocketState.off);
  });

  test('back in the foreground: the orders and the card are read again at once (live updates)', () async {
    await joined();
    live.didChangeAppLifecycleState(AppLifecycleState.paused);
    await settle();
    backend.calls.clear();
    surface.updates.clear();

    live.didChangeAppLifecycleState(AppLifecycleState.resumed);
    await settle();

    // Events sent while away are not waited for: read now.
    expect(backend.calls, contains('activeOrders'));
    expect(backend.calls, contains('tracking'));
    expect(surface.updates, isNotEmpty);
  });

  test('a wallet event reads the wallet again, and is not mistaken for an order', () async {
    final connection = await joined();
    var walletReads = 0;
    CustomerLiveUpdates.onWalletEvent = () => walletReads++;
    addTearDown(() => CustomerLiveUpdates.onWalletEvent = null);
    backend.calls.clear();

    connection.says('wallet.changed', {'kind': 'transfer_received', 'balance_centimes': 250000, 'event_id': 'e-9'}, 'private-customer.7');
    await settle();

    expect(walletReads, 1);
    expect(backend.calls, isNot(contains('activeOrders')));
  });
}
