import 'package:driver/app/locale_controller.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/features/chat/chat_core.dart';
import 'package:driver/features/chat/delivery_chat_screen.dart';
import 'package:driver/l10n/app_localizations.dart';
import 'package:driver/ui/map_sheet.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Messages between the driver and the customer (package "After ordering";
/// docs/ops/order-chat.md): the delivery carries the unread badge, quick
/// replies are one tap, read ticks come back, the server closes the chat.
void main() {
  test('the delivery says whether the chat is open and how many messages wait', () {
    final delivery = ActiveDelivery.fromJson(const {
      'id': 'd-1',
      'stage': 'toCustomer',
      'chat': {'available': true, 'unread': 3},
    });
    expect(delivery.chatAvailable, isTrue);
    expect(delivery.chatUnread, 3);

    final older = ActiveDelivery.fromJson(const {'id': 'd-1', 'stage': 'toCustomer'});
    expect(older.chatAvailable, isFalse);
    expect(older.chatUnread, 0);
  });

  testWidgets('the Message button shows the unread count', (tester) async {
    await tester.pumpWidget(MaterialApp(
      home: Scaffold(
        body: DriverQuickAction(icon: Icons.chat_bubble_outline, label: 'Message', tooltip: 'Message', onPressed: () {}, badge: 2),
      ),
    ));
    expect(find.text('2'), findsOneWidget);
  });

  group('the conversation', () {
    late _Server server;
    late ChatController chat;

    setUp(() {
      server = _Server();
      var n = 0;
      chat = ChatController(transport: server.call, path: '/driver/delivery/d-1/chat', newClientId: () => 'c-${++n}');
    });

    tearDown(() => chat.dispose());

    test('a quick reply goes as its code; the customer reading it ticks it', () async {
      await chat.refresh();
      await chat.sendQuickReply(chat.quickReplies.first);

      expect(server.sent.single['quick_reply'], 'on_my_way');
      final mine = chat.messages.single;
      expect(mine.text, 'On my way');
      expect(mine.read, isFalse);

      chat.onEvent('chat.read', {'up_to': mine.id});
      expect(chat.messages.single.read, isTrue);
    });

    test('the customer\'s messages are marked read when the screen is open', () async {
      server.messages.add({'id': 3, 'mine': false, 'text': 'Blue gate', 'sent_at': '2026-12-12T17:00:00Z'});
      await chat.open();
      expect(server.readUpTo, 3);
      chat.close();
    });

    test('a delivery taken away closes the chat with the server\'s words', () async {
      server.refusal = 'This delivery is no longer yours.';
      await chat.refresh();
      expect(chat.closed, isTrue);
      expect(chat.closedMessage, 'This delivery is no longer yours.');
    });
  });

  for (final (language, send) in [('en', 'Send'), ('fr', 'Envoyer'), ('ln', 'Envoyer')]) {
    testWidgets('the chat screen speaks $language (Lingala falls back to French)', (tester) async {
      final server = _Server();
      final chat = ChatController(transport: server.call, path: '/driver/delivery/d-1/chat');
      addTearDown(chat.dispose);

      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: DeliveryChatScreen(deliveryId: 'd-1', controller: chat),
      ));
      await tester.pumpAndSettle();

      expect(find.byTooltip(send), findsOneWidget);
      expect(find.byKey(const Key('chat-quick-on_my_way')), findsOneWidget);
      final l = AppLocalizations.of(tester.element(find.byType(DeliveryChatScreen)));
      expect(l.chatUnreadTooltip(2), contains('2'));

      await tester.enterText(find.byKey(const Key('chat-input')), 'Je suis en bas');
      await tester.tap(find.byKey(const Key('chat-send')));
      await tester.pumpAndSettle();
      expect(server.sent.last['text'], 'Je suis en bas');
    });
  }
}

class _Server {
  final List<Map<String, dynamic>> messages = [];
  final List<Map<String, dynamic>> sent = [];
  String? refusal;
  int readUpTo = 0;
  int _next = 10;

  Future<ChatAnswer> call(String method, String path, {Map<String, dynamic>? body, Map<String, String>? query}) async {
    if (refusal != null) return ChatAnswer.failed(message: refusal, status: 409, reason: 'not_party');
    if (path.endsWith('/read')) {
      readUpTo = body!['up_to'] as int;
      return const ChatAnswer.ok({'unread': 0});
    }
    if (path.endsWith('/typing')) return const ChatAnswer.ok({'ok': true});
    if (method == 'POST') {
      sent.add(body!);
      final stored = {
        'id': _next++,
        'mine': true,
        'text': body['quick_reply'] == 'on_my_way' ? 'On my way' : body['text'],
        'quick_reply': body['quick_reply'],
        'client_id': body['client_id'],
        'sent_at': '2026-12-12T17:05:00Z',
      };
      messages.add(stored);
      return ChatAnswer.ok(stored);
    }
    final after = int.tryParse(query?['after'] ?? '0') ?? 0;
    return ChatAnswer.ok({
      'other': {'role': 'customer', 'first_name': 'Jérôme'},
      'quick_replies': [
        {'code': 'on_my_way', 'text': 'On my way'},
        {'code': 'outside', 'text': "I'm outside"},
      ],
      'messages': messages.where((m) => (m['id'] as int) > after).toList(),
      'privacy_note': 'Phone numbers and email addresses are hidden in messages.',
    });
  }
}
