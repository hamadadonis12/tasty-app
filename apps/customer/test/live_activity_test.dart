import 'package:customer/domain/models/order_models.dart';
import 'package:customer/services/live_activity.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/services/order_deep_link.dart';
import 'package:customer/services/order_link.dart';
import 'package:customer/services/order_push_update.dart';
import 'package:customer/services/order_widget.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/recording_surface.dart';

LiveOrderCardContent content({String orderId = 'order-1', String status = 'picked_up', String stage = 'picked_up/toCustomer'}) =>
    LiveOrderCardContent(
      orderId: orderId,
      reference: 'TL-1000',
      status: status,
      etaAt: DateTime.utc(2026, 12, 10, 12, 45),
      restaurantName: 'Burger Palace',
      headline: 'Your order is on its way',
      etaWindow: 'Arriving around 12:45',
      driverName: 'Papy',
      progress: 0.8,
      onTime: true,
      stage: stage,
    );

/// The iPhone Live Activity, the home screen widgets and the closed app's
/// card: what the Dart side sends to the native side, and what it does with
/// what comes back. The native drawing itself can only be checked on a phone.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;

  group('the Live Activity state', () {
    test('has the Swift ContentState fields, by name', () {
      expect(content().toActivityState(), {
        'headline': 'Your order is on its way',
        'status': 'picked_up',
        'progress': 0.8,
        'etaEpoch': DateTime.utc(2026, 12, 10, 12, 45).millisecondsSinceEpoch / 1000,
        'driverName': 'Papy',
      });
    });

    test('says nothing it was not told', () {
      const bare = LiveOrderCardContent(
        orderId: 'o',
        restaurantName: 'R',
        headline: 'Sent to the restaurant',
        etaWindow: '',
        driverName: '',
        progress: 0.1,
        onTime: null,
        stage: 'placed/',
      );
      expect(bare.toActivityState()['etaEpoch'], isNull);
      expect(bare.toActivityState()['driverName'], isNull);
    });
  });

  group('the iPhone Live Activity', () {
    late List<MethodCall> calls;
    late bool supported;
    late List<String> sent;
    late List<String> forgotten;
    late LiveActivityMirror mirror;

    setUp(() {
      calls = [];
      supported = true;
      sent = [];
      forgotten = [];
      messenger.setMockMethodCallHandler(const MethodChannel(LiveActivityMirror.channelName), (call) async {
        calls.add(call);
        return switch (call.method) {
          'isSupported' => supported,
          'start' => true,
          _ => null,
        };
      });
      mirror = LiveActivityMirror(
        isIos: () => true,
        sendToken: (orderId, token) async => sent.add('$orderId $token'),
        forgetToken: (orderId) async => forgotten.add(orderId),
      );
    });

    tearDown(() => messenger.setMockMethodCallHandler(const MethodChannel(LiveActivityMirror.channelName), null));

    test('starts once for an order, then updates it', () async {
      expect(await mirror.show(content()), isTrue);
      expect(await mirror.show(content(stage: 'picked_up/arrived')), isTrue);

      expect(calls.map((c) => c.method), ['isSupported', 'start', 'update']);
      final start = calls[1].arguments as Map;
      expect(start['orderId'], 'order-1');
      expect(start['reference'], 'TL-1000');
      expect(start['restaurant'], 'Burger Palace');
      expect(start['etaLabel'], isNotEmpty);
      expect((start['state'] as Map)['headline'], 'Your order is on its way');
      expect(mirror.activeOrderId, 'order-1');
    });

    test('a second order on its way gets a card of its own, and the first stays', () async {
      await mirror.show(content());
      await mirror.show(content(orderId: 'order-2'));
      await mirror.show(content(stage: 'picked_up/arrived'));

      expect(calls.map((c) => c.method), ['isSupported', 'start', 'start', 'update']);
      expect((calls[2].arguments as Map)['orderId'], 'order-2');
      expect((calls[3].arguments as Map)['orderId'], 'order-1');
      expect(forgotten, isEmpty);
      expect(mirror.activeOrderIds, {'order-1', 'order-2'});

      // One ending leaves the other.
      await mirror.clear('order-1', last: content(status: 'delivered'));
      expect(mirror.activeOrderIds, {'order-2'});
      expect(mirror.activeOrderId, 'order-2');
    });

    test('the end of an order shows how it ended for a while, then the API forgets the card', () async {
      await mirror.show(content());
      await mirror.clear('order-1', last: content(status: 'delivered'));

      final end = calls.last.arguments as Map;
      expect(calls.last.method, 'end');
      expect(end['dismissAfterMinutes'], LiveActivityMirror.dismissAfterMinutes);
      expect((end['state'] as Map)['status'], 'delivered');
      expect(forgotten, ['order-1']);
      expect(mirror.activeOrderId, isNull);

      // Signing out removes it at once.
      await mirror.clear('order-1');
      expect((calls.last.arguments as Map)['dismissAfterMinutes'], 0);
    });

    test("the card's push token goes to the API; a card removed on the phone is forgotten", () async {
      await mirror.show(content());
      await mirror.handleNativeCall(const MethodCall('pushToken', {'orderId': 'order-1', 'token': 'abcdef'}));
      await mirror.handleNativeCall(const MethodCall('ended', {'orderId': 'order-1'}));

      expect(sent, ['order-1 abcdef']);
      expect(forgotten, ['order-1']);
      expect(mirror.activeOrderId, isNull);
    });

    test('where Live Activities are off, nothing starts and the notification card stays', () async {
      supported = false;
      expect(await mirror.show(content()), isFalse);
      expect(calls.map((c) => c.method), ['isSupported']);
    });

    test('never on Android', () async {
      final android = LiveActivityMirror(isIos: () => false, sendToken: (_, _) async {}, forgetToken: (_) async {});
      expect(await android.show(content()), isFalse);
      expect(calls, isEmpty);
    });
  });

  group('the lock-screen card with a Live Activity', () {
    test('the notification card steps aside while the Live Activity shows the order', () async {
      final surface = RecordingSurface();
      final otherSurface = RecordingSurface();
      final card = LiveOrderCard(surface: surface, mirrors: [_Mirror(shows: true)]);
      final other = LiveOrderCard(surface: otherSurface, mirrors: [_Mirror(shows: false)]);

      await card.show(_order('preparing'), null);
      await other.show(_order('preparing'), null);

      // On an iPhone with a Live Activity, no second card on the lock screen.
      expect(surface.updates, isEmpty);
      expect(otherSurface.updates, isNotEmpty);
    });

    test('every mirror hears of the end, with how the order ended', () async {
      final mirror = _Mirror(shows: false);
      final card = LiveOrderCard(surface: RecordingSurface(), mirrors: [mirror]);

      await card.show(_order('preparing'), null);
      await card.show(_order('delivered'), null);

      expect(mirror.cleared, ['order-1:delivered']);
    });
  });

  group('the home screen widgets', () {
    late List<MethodCall> calls;

    setUp(() {
      calls = [];
      messenger.setMockMethodCallHandler(const MethodChannel(OrderWidgetMirror.channelName), (call) async {
        calls.add(call);
        return null;
      });
    });

    tearDown(() => messenger.setMockMethodCallHandler(const MethodChannel(OrderWidgetMirror.channelName), null));

    test('get the order with their own words, and never replace the card', () async {
      final widget = OrderWidgetMirror(supported: () => true);

      expect(await widget.show(content()), isFalse);
      await widget.clear('order-1');

      expect(calls.map((c) => c.method), ['update', 'clear']);
      final update = calls.first.arguments as Map;
      expect(update['orderId'], 'order-1');
      expect(update['restaurant'], 'Burger Palace');
      expect(update['headline'], 'Your order is on its way');
      expect(update['progress'], 0.8);
      expect((update['labels'] as Map).keys, containsAll(['noOrder', 'order', 'arriving']));
    });
  });

  group('the closed Android app', () {
    final now = DateTime.utc(2026, 12, 10, 12, 30);

    test("reads the order push into the card, in the tracking screen's words", () {
      final card = OrderPushUpdate.contentFrom({
        'type': 'order.changed',
        'order_id': 'order-1',
        'status': 'picked_up',
        'restaurant': 'Burger Palace',
        'reference': 'TL-1000',
        'eta_at': '2026-12-10T12:45:00Z',
        'driver': 'Papy',
      }, now: now)!;

      expect(card.orderId, 'order-1');
      expect(card.restaurantName, 'Burger Palace');
      expect(card.headline, 'Your order is on its way');
      expect(card.driverName, 'Papy');
      expect(card.etaAt, DateTime.utc(2026, 12, 10, 12, 45));
      expect(card.onTime, isTrue);
    });

    test('the end of the order removes the card; other pushes are left alone', () {
      final delivered = {'type': 'order.changed', 'order_id': 'order-1', 'status': 'delivered'};
      expect(OrderPushUpdate.ends(delivered), isTrue);
      expect(OrderPushUpdate.contentFrom(delivered, now: now), isNull);
      expect(OrderPushUpdate.isOrderPush({'type': 'offers', 'order_id': 'x', 'status': 'y'}), isFalse);
      expect(OrderPushUpdate.contentFrom({'type': 'order.changed'}, now: now), isNull);
    });
  });

  group('links from the cards and widgets', () {
    test('find the order in the link and in the route Flutter makes of it', () {
      expect(OrderDeepLinks.orderIdFrom(Uri.parse('tastylife://open/order/0f3c-11')), '0f3c-11');
      expect(OrderDeepLinks.orderIdFrom(Uri.parse('/order/0f3c-11')), '0f3c-11');
      expect(OrderDeepLinks.orderIdFrom(Uri.parse('tastylife://open/home')), isNull);
      expect(OrderDeepLinks.orderIdFrom(Uri.parse('tastylife://open/order/../../x')), isNull);
    });

    test('open the order through OrderLink, which waits for Home', () {
      final link = OrderLink();
      final opened = <String?>[];
      final links = OrderDeepLinks(link: link);

      expect(links.handle(Uri.parse('tastylife://open/order/abc')), isTrue);
      expect(link.hasPending, isTrue);
      link.attach(opened.add);
      expect(opened, ['abc']);

      expect(links.handle(Uri.parse('https://example.com/order/abc')), isFalse);
    });
  });
}

class _Mirror implements LiveOrderMirror {
  _Mirror({required this.shows});

  final bool shows;
  final List<String> cleared = [];

  @override
  Future<bool> show(LiveOrderCardContent content) async => shows;

  @override
  Future<void> clear(String orderId, {LiveOrderCardContent? last}) async => cleared.add('$orderId:${last?.status}');
}

CustomerOrder _order(String status) => CustomerOrder(
      id: 'order-1',
      reference: 'TL-1000',
      status: status,
      isActive: status != 'delivered' && status != 'cancelled',
      restaurant: 'Burger Palace',
      itemCount: 1,
      totalCentimes: 100000,
    );
