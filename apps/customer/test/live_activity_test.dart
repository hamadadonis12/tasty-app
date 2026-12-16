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
      headline: 'On the way to you',
      sentence: 'Your order is on its way',
      etaWindow: '12:40 – 12:55',
      etaFrom: DateTime.utc(2026, 12, 10, 12, 40),
      etaTo: DateTime.utc(2026, 12, 10, 12, 55),
      driverName: 'Papy',
      vehicleModel: 'TVS Apache',
      plate: 'KN 1234 AB',
      step: 2,
      stepFraction: 0.5,
      onTime: true,
      stage: stage,
      logoAsset: 'assets/logos/burger-lab.png',
    );

/// The iPhone Live Activity, the home screen widgets and the closed app's
/// card: what the Dart side sends to the native side, and what it does with
/// what comes back. The native drawing itself can only be checked on a phone.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;

  group('the Live Activity state', () {
    test('has the Swift ContentState fields, by name and in order', () {
      final state = content().toActivityState();
      expect(state, {
        'restaurant': 'Burger Palace',
        'headline': 'Your order is on its way',
        'status': 'picked_up',
        'step': 2,
        'stepFraction': 0.5,
        'etaFrom': DateTime.utc(2026, 12, 10, 12, 40).millisecondsSinceEpoch / 1000,
        'etaTo': DateTime.utc(2026, 12, 10, 12, 55).millisecondsSinceEpoch / 1000,
        'onTime': true,
        'driverName': 'Papy',
        'vehicleModel': 'TVS Apache',
        'plate': 'KN 1234 AB',
        'driverAvatar': null,
        'reference': 'TL-1000',
        'deepLink': 'tastylife://open/order/order-1',
      });
      // The same order as the API sends (LiveActivityTest::STATE_FIELDS).
      expect(state.keys.toList(), [
        'restaurant', 'headline', 'status', 'step', 'stepFraction', 'etaFrom', 'etaTo', 'onTime',
        'driverName', 'vehicleModel', 'plate', 'driverAvatar', 'reference', 'deepLink',
      ]);
    });

    test('says nothing it was not told', () {
      const bare = LiveOrderCardContent(
        orderId: 'o',
        restaurantName: 'R',
        headline: 'Sent to the restaurant',
        etaWindow: '',
        driverName: '',
        onTime: null,
        stage: 'placed/',
      );
      final state = bare.toActivityState();
      for (final field in ['etaFrom', 'etaTo', 'onTime', 'driverName', 'vehicleModel', 'plate', 'driverAvatar']) {
        expect(state[field], isNull, reason: field);
      }
      // Without a sentence, the stage's words.
      expect(state['headline'], 'Sent to the restaurant');
    });
  });

  group('the iPhone Live Activity', () {
    late List<MethodCall> calls;
    late bool supported;
    late Object? appGroup;
    late List<String> sent;
    late List<String> forgotten;
    late LiveActivityMirror mirror;

    setUp(() {
      calls = [];
      supported = true;
      appGroup = {'id': 'group.com.hagobsarkissian.tastylife', 'reachable': true};
      sent = [];
      forgotten = [];
      messenger.setMockMethodCallHandler(const MethodChannel(LiveActivityMirror.channelName), (call) async {
        calls.add(call);
        return switch (call.method) {
          'isSupported' => supported,
          'appGroup' => appGroup,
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

      // The App Group is asked about once, before the first card.
      expect(calls.map((c) => c.method), ['isSupported', 'appGroup', 'start', 'update']);
      final start = calls[2].arguments as Map;
      expect(start['orderId'], 'order-1');
      expect(start['reference'], 'TL-1000');
      expect(start['restaurant'], 'Burger Palace');
      // The logos to copy into the App Group, and the card's own words.
      expect(start['logoAsset'], 'assets/logos/burger-lab.png');
      expect(start['appLogoAsset'], 'assets/logos/tasty-life.png');
      expect((start['labels'] as Map).keys, containsAll(['onTime', 'late', 'track', 'sent', 'preparing', 'onTheWay']));
      expect((start['state'] as Map)['headline'], 'Your order is on its way');
      expect(mirror.activeOrderId, 'order-1');
    });

    test('a second order on its way gets a card of its own, and the first stays', () async {
      await mirror.show(content());
      await mirror.show(content(orderId: 'order-2'));
      await mirror.show(content(stage: 'picked_up/arrived'));

      expect(calls.map((c) => c.method), ['isSupported', 'appGroup', 'start', 'start', 'update']);
      expect((calls[3].arguments as Map)['orderId'], 'order-2');
      expect((calls[4].arguments as Map)['orderId'], 'order-1');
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

    test('the App Group comes from the native side (APP_GROUP_ID), asked once', () async {
      expect(mirror.appGroupId, isNull);
      await mirror.show(content());
      await mirror.show(content(orderId: 'order-2'));

      expect(calls.where((c) => c.method == 'appGroup'), hasLength(1));
      expect(mirror.appGroupId, 'group.com.hagobsarkissian.tastylife');
      expect(mirror.appGroupReachable, isTrue);
    });

    test('an App Group not shared with the app is noted, and the card still starts', () async {
      appGroup = {'id': 'group.com.hagobsarkissian.tastylife', 'reachable': false};
      expect(await mirror.show(content()), isTrue);
      expect(mirror.appGroupReachable, isFalse);
      expect(calls.map((c) => c.method), ['isSupported', 'appGroup', 'start']);
    });

    test('an older native side that does not know "appGroup" changes nothing', () async {
      messenger.setMockMethodCallHandler(const MethodChannel(LiveActivityMirror.channelName), (call) async {
        calls.add(call);
        return switch (call.method) {
          'isSupported' => true,
          'appGroup' => throw MissingPluginException(),
          'start' => true,
          _ => null,
        };
      });
      expect(await mirror.show(content()), isTrue);
      expect(await mirror.show(content(orderId: 'order-2')), isTrue);
      expect(mirror.appGroupId, isNull);
      expect(mirror.appGroupReachable, isNull);
      expect(calls.map((c) => c.method), ['isSupported', 'appGroup', 'start', 'start']);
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
      // The Live Activity's fields, so both systems draw the same card.
      expect(update['step'], 2);
      expect(update['stepFraction'], 0.5);
      expect(update['vehicleModel'], 'TVS Apache');
      expect(update['plate'], 'KN 1234 AB');
      expect(update['deepLink'], 'tastylife://open/order/order-1');
      expect(update['logoAsset'], 'assets/logos/burger-lab.png');
      final labels = update['labels'] as Map;
      expect(labels.keys, containsAll(['noOrder', 'order', 'onTime', 'late', 'track', 'sentencePreparing']));
      // A template the Android side fills in while the app is closed.
      expect(labels['sentencePreparing'], contains('{restaurant}'));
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
        'vehicle_model': 'TVS Apache',
        'plate': 'KN 1234 AB',
      }, now: now)!;

      expect(card.orderId, 'order-1');
      expect(card.restaurantName, 'Burger Palace');
      expect(card.headline, 'Your order is on its way');
      expect(card.driverName, 'Papy');
      expect(card.etaAt, DateTime.utc(2026, 12, 10, 12, 45));
      expect(card.onTime, isTrue);
      expect(card.vehicleModel, 'TVS Apache');
      expect(card.plate, 'KN 1234 AB');
      expect(card.sentence, 'Your order is on its way');
      // The server's window: 12:40 - 12:55.
      expect(card.etaFrom, DateTime.utc(2026, 12, 10, 12, 40));
      expect(card.etaTo, DateTime.utc(2026, 12, 10, 12, 55));
    });

    test('the end of the order removes the card; other pushes are left alone', () {
      final delivered = {'type': 'order.changed', 'order_id': 'order-1', 'status': 'delivered'};
      expect(OrderPushUpdate.ends(delivered), isTrue);
      expect(OrderPushUpdate.contentFrom(delivered, now: now), isNull);
      expect(OrderPushUpdate.isOrderPush({'type': 'offers', 'order_id': 'x', 'status': 'y'}), isFalse);
      expect(OrderPushUpdate.contentFrom({'type': 'order.changed'}, now: now), isNull);
    });

    test('the silent card update (a new window, running late, a new driver) is an order push too', () {
      final card = {'type': 'order.card', 'order_id': 'order-1', 'status': 'picked_up', 'restaurant': 'Burger Lab', 'eta_at': '2026-12-10T12:50:00Z'};
      expect(OrderPushUpdate.isOrderPush(card), isTrue);
      expect(OrderPushUpdate.contentFrom(card, now: now), isNotNull);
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
