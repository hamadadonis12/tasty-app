import 'package:customer/api/api_error.dart';
import 'package:customer/api/result.dart';
import 'package:customer/data/api_after_order_repository.dart';
import 'package:customer/domain/models/after_order_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/chat/chat_core.dart';
import 'package:customer/features/chat/order_chat.dart';
import 'package:customer/features/orders/order_problem_screen.dart';
import 'package:customer/features/orders/rate_order_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/tracking/customer_map.dart';
import 'package:customer/features/tracking/order_timeline.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Package "After ordering": the tracking timeline and map line, help from
/// the order with items and photos, rating with tags and a tip on one
/// screen, and the chat with the driver.
void main() {
  group('tracking: the time of each step', () {
    final placed = DateTime(2026, 12, 12, 19, 2);
    List<OrderStep> history(Map<String, int> minutes) => [
          for (final e in minutes.entries) OrderStep(status: e.key, at: placed.add(Duration(minutes: e.value))),
        ];

    test('the API\'s status_history is read, oldest first, unreadable entries left out', () {
      final tracking = OrderTracking.fromJson({
        'order': {
          'id': 'o-1',
          'status': 'preparing',
          'status_history': [
            {'status': 'placed', 'at': '2026-12-12T17:02:00Z'},
            {'status': 'accepted', 'at': '2026-12-12T17:04:00Z'},
            {'status': 'preparing'},
            'nonsense',
          ],
        },
        'chat': {'available': true, 'unread': 2},
      });

      expect(tracking.statusHistory.map((s) => s.status), ['placed', 'accepted']);
      expect(tracking.chatAvailable, isTrue);
      expect(tracking.chatUnread, 2);
      expect(OrderTracking.fromJson(const {}).chatAvailable, isFalse);
    });

    test('reached steps carry their time, the latest is current, the rest come next without a time', () {
      final steps = OrderTimeline.stepsFor(history({'placed': 0, 'accepted': 2, 'preparing': 3}), 'preparing');

      expect(steps.map((s) => s.status), ['placed', 'accepted', 'preparing', 'ready', 'picked_up', 'delivered']);
      expect(steps[0].state, TimelineState.done);
      expect(steps[1].at, placed.add(const Duration(minutes: 2)));
      expect(steps[2].state, TimelineState.current);
      expect(steps[3].state, TimelineState.next);
      expect(steps[3].at, isNull);
    });

    test('a step outside the usual ones is placed where it happened', () {
      final steps = OrderTimeline.stepsFor(history({'placed': 0, 'accepted': 1, 'preparing': 2, 'ready': 10, 'dispatched': 12}), 'dispatched');

      expect(steps.map((s) => s.status).toList().indexOf('dispatched'), 4);
      expect(steps[4].state, TimelineState.current);
    });

    test('a cancelled order shows what happened, then the cancellation, not the steps it will never reach', () {
      final steps = OrderTimeline.stepsFor(history({'placed': 0, 'cancelled': 3}), 'cancelled');

      expect(steps.map((s) => s.status), ['placed', 'cancelled']);
      expect(steps.last.state, TimelineState.done);
    });

    test('a pickup has no driver step', () {
      final steps = OrderTimeline.stepsFor(history({'placed': 0}), 'placed', pickup: true);
      expect(steps.map((s) => s.status), isNot(contains('picked_up')));
    });

    testWidgets('the timeline shows each time', (tester) async {
      await tester.pumpWidget(MaterialApp(
        home: Scaffold(body: OrderTimeline(history: history({'placed': 0, 'accepted': 2}), status: 'accepted')),
      ));

      expect(find.byKey(const Key('timeline-placed-time')), findsOneWidget);
      expect(find.byKey(const Key('timeline-accepted-time')), findsOneWidget);
      expect(find.byKey(const Key('timeline-ready-time')), findsNothing);
    });
  });

  group('tracking: the map', () {
    const pickup = MapMarker(id: 'pickup', lat: -4.30, lng: 15.30, label: 'Burger Lab', kind: MapMarkerKind.pickup);
    const dropoff = MapMarker(id: 'dropoff', lat: -4.32, lng: 15.32, label: 'Home', kind: MapMarkerKind.dropoff);
    const driver = MapMarker(id: 'driver', lat: -4.31, lng: 15.29, label: 'Patrick', kind: MapMarkerKind.driver);

    test('the line goes through the restaurant before the food is collected, straight home after', () {
      expect(CustomerMap.routeFor([pickup, dropoff, driver], collected: false).length, 3);
      final after = CustomerMap.routeFor([pickup, dropoff, driver], collected: true);
      expect(after.length, 2);
      expect(after.first.lat, driver.lat);
      expect(after.last.lat, dropoff.lat);
    });

    test('no driver position, no line', () {
      expect(CustomerMap.routeFor([pickup, dropoff], collected: false), isEmpty);
    });

    test('the marker moves between two real positions and never past the latest', () {
      const from = (lat: 0.0, lng: 0.0);
      const to = (lat: 1.0, lng: 2.0);
      expect(CustomerMap.between(from, to, 0.5), (lat: 0.5, lng: 1.0));
      expect(CustomerMap.between(from, to, 1.7), to);
    });

    test('a long gap is a jump, not a glide', () {
      expect(CustomerMap.metresBetween(-4.30, 15.30, -4.30, 15.301), lessThan(CustomerMap.glideUpToMetres));
      expect(CustomerMap.metresBetween(-4.30, 15.30, -4.40, 15.30), greaterThan(CustomerMap.glideUpToMetres));
    });
  });

  group('help from the order', () {
    test('items and the reason go as the API reads them', () {
      final fields = ApiAfterOrderRepository.problemFields(
        reason: ProblemReason.missingItems,
        items: const [ProblemItem(lineId: 'l-1', quantity: 2)],
        description: '  The fries  ',
      );

      expect(fields, {
        'reason_code': 'missing_items',
        'description': 'The fries',
        'items[0][line_id]': 'l-1',
        'items[0][quantity]': '2',
      });
    });

    test('a pickup cannot be "never arrived" or "late"', () {
      final pickup = _order({'fulfilment': 'pickup'});
      expect(OrderProblemScreen.reasonsFor(pickup), isNot(contains(ProblemReason.notDelivered)));
      expect(OrderProblemScreen.reasonsFor(_order({})), contains(ProblemReason.notDelivered));
    });

    group('the screen', () {
      late FakeAfterOrder repo;

      setUp(() {
        installFakeBackend(FakeBackend(), signedIn: true);
        repo = FakeAfterOrder();
        final current = CustomerServices.instance;
        CustomerServices.install(CustomerServices(config: current.config, session: current.session, afterOrder: repo));
      });

      tearDown(teardownFakeBackend);

      testWidgets('a missing item: pick the dish and how many, add a photo, read the answer', (tester) async {
        await tester.pumpWidget(MaterialApp(
          home: OrderProblemScreen(order: _order({}), pickImage: (_) async => '/tmp/photo.jpg'),
        ));

        await tester.tap(find.byKey(const Key('problem-reason-missing_items')));
        await tester.pump();
        // A problem about dishes needs one chosen.
        expect(tester.widget<FilledButton>(find.byKey(const Key('problem-send'))).onPressed, isNull);

        await tester.tap(find.byKey(const Key('problem-item-l-2-check')));
        await tester.pump();
        await tester.tap(find.byKey(const Key('problem-item-l-2-less')));
        await tester.pump();
        expect(find.text('1'), findsOneWidget);

        await tester.ensureVisible(find.byKey(const Key('problem-photo-gallery')));
        await tester.tap(find.byKey(const Key('problem-photo-gallery')));
        await tester.pump();
        expect(find.byKey(const Key('problem-photo-0')), findsOneWidget);

        await tester.ensureVisible(find.byKey(const Key('problem-send')));
        await tester.tap(find.byKey(const Key('problem-send')));
        await tester.pumpAndSettle();

        expect(repo.reason, ProblemReason.missingItems);
        expect(repo.items.single.lineId, 'l-2');
        expect(repo.items.single.quantity, 1);
        expect(repo.photos, ['/tmp/photo.jpg']);
        expect(find.byKey(const Key('problem-answer-message')), findsOneWidget);
        expect(find.text('Sorry about that. We have added 30 points (3 000 FC) to your account.'), findsOneWidget);
      });

      testWidgets('"never arrived" needs no dishes', (tester) async {
        repo.answer = const ProblemResult(disputeId: 'd-1', outcome: 'case', message: 'Thank you. Our team will look at it and reply by 20:15.');
        await tester.pumpWidget(MaterialApp(home: OrderProblemScreen(order: _order({}))));

        await tester.tap(find.byKey(const Key('problem-reason-not_delivered')));
        await tester.pump();
        await tester.ensureVisible(find.byKey(const Key('problem-send')));
        await tester.tap(find.byKey(const Key('problem-send')));
        await tester.pumpAndSettle();

        expect(repo.items, isEmpty);
        expect(find.text('Thank you. Our team will look at it and reply by 20:15.'), findsOneWidget);
      });

      testWidgets('a refusal is shown under the form', (tester) async {
        repo.fail = true;
        await tester.pumpWidget(MaterialApp(home: OrderProblemScreen(order: _order({}))));

        await tester.tap(find.byKey(const Key('problem-reason-late_delivery')));
        await tester.pump();
        await tester.ensureVisible(find.byKey(const Key('problem-send')));
        await tester.tap(find.byKey(const Key('problem-send')));
        await tester.pumpAndSettle();

        expect(find.byKey(const Key('problem-error')), findsOneWidget);
      });
    });
  });

  group('rate and tip on one screen', () {
    late FakeAfterOrder repo;

    setUp(() {
      RatingPrompt.reset();
      installFakeBackend(FakeBackend(), signedIn: true);
      repo = FakeAfterOrder();
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, afterOrder: repo));
    });

    tearDown(teardownFakeBackend);

    testWidgets('tags follow the score; food, driver, tags and comment are sent', (tester) async {
      await tester.pumpWidget(MaterialApp(home: RateOrderScreen(order: _order({'status': 'delivered'}))));
      await tester.pumpAndSettle();

      // No tip offered for this order (no tip options).
      expect(find.byKey(const Key('rate-tip')), findsNothing);

      await tester.tap(find.byKey(const Key('rate-food-5')));
      await tester.pump();
      expect(find.byKey(const Key('rate-food-tag-hot')), findsOneWidget);
      expect(find.byKey(const Key('rate-food-tag-cold')), findsNothing);
      await tester.tap(find.byKey(const Key('rate-food-tag-hot')));

      await tester.ensureVisible(find.byKey(const Key('rate-driver-2')));
      await tester.tap(find.byKey(const Key('rate-driver-2')));
      await tester.pump();
      expect(find.byKey(const Key('rate-driver-tag-late')), findsOneWidget);
      await tester.ensureVisible(find.byKey(const Key('rate-driver-tag-late')));
      await tester.tap(find.byKey(const Key('rate-driver-tag-late')));

      await tester.ensureVisible(find.byKey(const Key('rate-comment')));
      await tester.enterText(find.byKey(const Key('rate-comment')), 'Good');
      await tester.ensureVisible(find.byKey(const Key('rate-send')));
      await tester.tap(find.byKey(const Key('rate-send')));
      await tester.pumpAndSettle();

      expect(repo.rated, {'food': 5, 'driver': 2, 'foodTags': ['hot'], 'driverTags': ['late'], 'comment': 'Good'});
    });

    testWidgets('a tag chosen for a score that then changed is not sent', (tester) async {
      await tester.pumpWidget(MaterialApp(home: RateOrderScreen(order: _order({'status': 'delivered'}))));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('rate-food-5')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('rate-food-tag-hot')));
      await tester.tap(find.byKey(const Key('rate-food-2')));
      await tester.pump();
      await tester.ensureVisible(find.byKey(const Key('rate-send')));
      await tester.tap(find.byKey(const Key('rate-send')));
      await tester.pumpAndSettle();

      expect(repo.rated['foodTags'], isEmpty);
    });

    testWidgets('shown on its own once: marked seen, never asked twice', (tester) async {
      repo.screen = _screen(prompt: true);
      final order = _order({'status': 'delivered'});
      await tester.pumpWidget(MaterialApp(
        home: Builder(
          builder: (context) => TextButton(
            onPressed: () => RatingPrompt.maybeShowFor(context, order),
            child: const Text('go'),
          ),
        ),
      ));

      await tester.tap(find.text('go'));
      await tester.pumpAndSettle();
      expect(find.byType(RateOrderScreen), findsOneWidget);
      expect(repo.seen, ['o-1']);

      await tester.tap(find.byKey(const Key('rate-later')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('go'));
      await tester.pumpAndSettle();
      expect(find.byType(RateOrderScreen), findsNothing);
    });
  });

  group('chat with the driver', () {
    late FakeChatServer server;
    late ChatController chat;

    setUp(() {
      server = FakeChatServer();
      var n = 0;
      chat = ChatController(transport: server.call, path: '/customer/orders/o-1/chat', newClientId: () => 'client-${++n}');
    });

    tearDown(() => chat.dispose());

    test('reads the conversation, the other person by first name, the quick replies', () async {
      server.messages.add(server.message(1, mine: false, text: 'On my way'));
      await chat.refresh();

      expect(chat.otherName, 'Patrick');
      expect(chat.quickReplies.map((q) => q.code), ['leave_at_door', 'coming_down']);
      expect(chat.messages.single.text, 'On my way');
      expect(chat.unread, 1);
    });

    test('a message shows at once and is replaced by the server\'s copy, numbers hidden', () async {
      await chat.refresh();
      final sending = chat.sendText('Call me on 0812345678');
      expect(chat.messages.single.sending, isTrue);
      await sending;

      expect(chat.messages.single.sending, isFalse);
      expect(chat.messages.single.text, 'Call me on •••');
      expect(chat.messages.single.masked, isTrue);
      expect(server.sent.single['client_id'], 'client-1');
    });

    test('a message that did not go is marked, and tried again with the same id', () async {
      await chat.refresh();
      server.offline = true;
      await chat.sendText('Hello');
      expect(chat.messages.single.failed, isTrue);

      server.offline = false;
      await chat.retry(chat.messages.single);
      expect(chat.messages.single.failed, isFalse);
      expect(server.sent.last['client_id'], 'client-1');
      expect(chat.messages, hasLength(1));
    });

    test('opening it marks the driver\'s messages read; their read tick comes back by event', () async {
      server.messages.add(server.message(4, mine: false, text: 'Here'));
      await chat.open();
      expect(server.readUpTo, 4);
      expect(chat.unread, 0);

      await chat.sendText('Coming');
      final mine = chat.messages.last;
      expect(mine.read, isFalse);
      chat.onEvent('chat.read', {'up_to': mine.id});
      expect(chat.messages.last.read, isTrue);
      chat.close();
    });

    test('typing shows for a few seconds', () {
      chat.onEvent('chat.typing', const {});
      expect(chat.otherTyping, isTrue);
    });

    test('after the 30 minutes the server refuses and the chat says so', () async {
      server.closedWith = 'Messages are possible during the delivery and up to 30 minutes after it.';
      await chat.refresh();

      expect(chat.closed, isTrue);
      expect(chat.closedMessage, contains('30 minutes'));
    });

    test('the "typing" signal is sent at most every few seconds', () {
      chat.typing();
      chat.typing();
      expect(server.typing, 1);
    });

    testWidgets('the screen: privacy note, quick reply, send', (tester) async {
      server.messages.add(server.message(1, mine: false, text: 'On my way'));
      await tester.pumpWidget(MaterialApp(home: OrderChatScreen(orderId: 'o-1', controller: chat)));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('chat-privacy-note')), findsOneWidget);
      expect(find.text('On my way'), findsOneWidget);

      await tester.tap(find.byKey(const Key('chat-quick-coming_down')));
      await tester.pumpAndSettle();
      expect(server.sent.last['quick_reply'], 'coming_down');

      await tester.enterText(find.byKey(const Key('chat-input')), 'Blue gate');
      await tester.tap(find.byKey(const Key('chat-send')));
      await tester.pumpAndSettle();
      expect(server.sent.last['text'], 'Blue gate');
      expect(find.text('Blue gate'), findsOneWidget);
    });

    testWidgets('the button carries the unread count', (tester) async {
      await tester.pumpWidget(const MaterialApp(home: Scaffold(body: ChatWithDriverButton(orderId: 'o-1', unread: 3))));
      expect(find.text('3'), findsOneWidget);
    });
  });
}

CustomerOrder _order(Map<String, dynamic> extra) => CustomerOrder.fromJson({
      'id': 'o-1',
      'reference': 'TL-0001',
      'status': 'delivered',
      'total_centimes': 1000000,
      'currency': 'CDF',
      'restaurant': 'Burger Lab',
      'items': [
        {'line_id': 'l-1', 'name': 'Burger', 'quantity': 1, 'unit_price_centimes': 500000, 'line_total_centimes': 500000},
        {'line_id': 'l-2', 'name': 'Fries', 'quantity': 2, 'unit_price_centimes': 250000, 'line_total_centimes': 500000},
      ],
      ...extra,
    });

RatingScreen _screen({bool prompt = false}) => RatingScreen(
      rateable: true,
      prompt: prompt,
      driverRateable: true,
      restaurantTags: const [
        RatingTag(code: 'hot', label: 'Arrived hot', positive: true),
        RatingTag(code: 'cold', label: 'Arrived cold', positive: false),
      ],
      driverTags: const [
        RatingTag(code: 'friendly', label: 'Friendly', positive: true),
        RatingTag(code: 'late', label: 'Late', positive: false),
      ],
    );

class FakeAfterOrder implements AfterOrderRepository {
  RatingScreen screen = _screen();
  Map<String, Object?> rated = {};
  final List<String> seen = [];
  ProblemReason? reason;
  List<ProblemItem> items = const [];
  List<String> photos = const [];
  bool fail = false;
  ProblemResult answer = const ProblemResult(
    disputeId: 'd-1',
    outcome: 'points',
    message: 'Sorry about that. We have added 30 points (3 000 FC) to your account.',
    amountMinor: 300000,
    points: 30,
  );

  @override
  Future<Result<RatingScreen>> ratingScreen(String orderId) async => Success(screen);

  @override
  Future<Result<void>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    List<String> restaurantTags = const [],
    List<String> driverTags = const [],
    String? comment,
  }) async {
    rated = {'food': restaurantScore, 'driver': driverScore, 'foodTags': restaurantTags, 'driverTags': driverTags, 'comment': comment};
    return const Success<void>(null);
  }

  @override
  Future<Result<void>> ratingPromptSeen(String orderId) async {
    seen.add(orderId);
    return const Success<void>(null);
  }

  @override
  Future<Result<ProblemResult>> reportProblem(
    String orderId, {
    required ProblemReason reason,
    List<ProblemItem> items = const [],
    String? description,
    List<String> photoPaths = const [],
    required String idempotencyKey,
  }) async {
    this.reason = reason;
    this.items = items;
    photos = photoPaths;
    if (fail) {
      return Failure(ApiFailure(code: ApiErrorCode.validationFailed, message: 'Problems can be reported once the order is finished.'));
    }
    return Success(answer);
  }
}

/// The chat API as the server answers it.
class FakeChatServer {
  final List<Map<String, dynamic>> messages = [];
  final List<Map<String, dynamic>> sent = [];
  bool offline = false;
  String? closedWith;
  int readUpTo = 0;
  int typing = 0;
  int _next = 10;

  Map<String, dynamic> message(int id, {required bool mine, required String text, String? clientId, bool masked = false, String? quickReply}) => {
        'id': id,
        'mine': mine,
        'from': mine ? 'customer' : 'driver',
        'text': text,
        'quick_reply': quickReply,
        'masked': masked,
        'client_id': clientId,
        'sent_at': '2026-12-12T17:10:00Z',
        'read_at': null,
      };

  Future<ChatAnswer> call(String method, String path, {Map<String, dynamic>? body, Map<String, String>? query}) async {
    if (offline) return const ChatAnswer.failed(message: 'No connection.', network: true);
    if (closedWith != null) return ChatAnswer.failed(message: closedWith, status: 409, reason: 'window_closed');

    if (path.endsWith('/read')) {
      readUpTo = body!['up_to'] as int;
      return const ChatAnswer.ok({'unread': 0});
    }
    if (path.endsWith('/typing')) {
      typing++;
      return const ChatAnswer.ok({'ok': true});
    }
    if (method == 'POST') {
      sent.add(body!);
      final existing = messages.where((m) => m['client_id'] != null && m['client_id'] == body['client_id']).firstOrNull;
      if (existing != null) return ChatAnswer.ok(existing);
      final text = (body['text'] as String?)?.replaceAll(RegExp(r'\d{6,}'), '•••');
      final quick = body['quick_reply'] as String?;
      final stored = message(_next++,
          mine: true,
          text: quick != null ? 'I\'m coming' : text!,
          clientId: body['client_id'] as String?,
          masked: text != null && text.contains('•••'),
          quickReply: quick);
      messages.add(stored);
      return ChatAnswer.ok(stored);
    }

    final after = int.tryParse(query?['after'] ?? '0') ?? 0;
    return ChatAnswer.ok({
      'open': true,
      'me': 'customer',
      'other': {'role': 'driver', 'first_name': 'Patrick'},
      'unread': messages.where((m) => m['mine'] == false).length,
      'quick_replies': [
        {'code': 'leave_at_door', 'text': 'Leave it at the door'},
        {'code': 'coming_down', 'text': "I'm coming"},
      ],
      'messages': messages.where((m) => (m['id'] as int) > after).toList(),
      'privacy_note': 'Phone numbers and email addresses are hidden in messages.',
    });
  }
}
