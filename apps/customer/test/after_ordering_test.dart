import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/chat/chat_core.dart';
import 'package:customer/features/chat/order_chat.dart';
import 'package:customer/features/tracking/customer_map.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Package "After ordering": the map's dashed line and the chat with the
/// driver. Rating and help from the order are main's (order_rating_card,
/// help_sheet) and tested with them.
void main() {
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

    test('the tracking answer says whether the chat is open and how many are unread', () {
      final tracking = OrderTracking.fromJson({
        'order': {'id': 'o-1', 'status': 'delivered'},
        'chat': {'available': true, 'unread': 2},
      });
      expect(tracking.chatAvailable, isTrue);
      expect(tracking.chatUnread, 2);
      final none = OrderTracking.fromJson({'order': {'id': 'o-1', 'status': 'delivered'}});
      expect(none.chatAvailable, isFalse);
      expect(none.chatUnread, 0);
    });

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
