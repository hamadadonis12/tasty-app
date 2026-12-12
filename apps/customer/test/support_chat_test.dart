import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/notification_models.dart';
import 'package:customer/features/support/support_chat.dart';
import 'package:customer/l10n/tr.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Live chat with support and marketing agreement in the customer app
/// (close-out).
void main() {
  tearDown(() {
    AppLocale.override = 'en';
    AppLocale.languageCode = 'fr';
  });

  Map<String, dynamic> thread(List<Map<String, dynamic>> messages, {String status = 'active', String? outcome}) => {
        'id': 'ch-1',
        'reference': 'CH-1',
        'status': status,
        'outcome': outcome,
        'messages': messages,
      };

  ({SupportChatApi api, List<http.Request> sent}) fakeApi(Map<String, dynamic>? Function(http.Request) answer) {
    final sent = <http.Request>[];
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      httpClient: MockClient((request) async {
        sent.add(request);
        return http.Response(jsonEncode({'data': answer(request)}), request.method == 'POST' ? 201 : 200,
            headers: {'content-type': 'application/json'});
      }),
    );
    return (api: SupportChatApi(client), sent: sent);
  }

  testWidgets('shows the conversation and sends a message with the order it is about', (tester) async {
    var lines = <Map<String, dynamic>>[
      {'id': 'm1', 'author': 'customer', 'body': 'Where is my food?', 'at': '2026-12-12T10:00:00Z'},
      {'id': 'm2', 'author': 'system', 'body': 'taken', 'at': '2026-12-12T10:01:00Z'},
      {'id': 'm3', 'author': 'agent', 'body': 'It is on its way.', 'at': '2026-12-12T10:02:00Z'},
    ];
    final fake = fakeApi((request) {
      if (request.method == 'POST') {
        lines = [...lines, {'id': 'm4', 'author': 'customer', 'body': 'Thanks', 'at': '2026-12-12T10:03:00Z'}];
      }
      return thread(lines);
    });

    await tester.pumpWidget(MaterialApp(home: SupportChatScreen(api: fake.api, orderId: 'o-1', pollEvery: const Duration(hours: 1))));
    await tester.pumpAndSettle();

    expect(find.text('Where is my food?'), findsOneWidget);
    expect(find.text('It is on its way.'), findsOneWidget);
    expect(find.text('Someone from support is with you'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('support-chat-input')), 'Thanks');
    await tester.tap(find.byKey(const Key('support-chat-send')));
    await tester.pumpAndSettle();

    final post = fake.sent.firstWhere((r) => r.method == 'POST');
    expect(post.url.path, '/api/v1/customer/support/chat/messages');
    // An open chat: the order is not sent again.
    expect(jsonDecode(post.body), {'body': 'Thanks'});
    expect(find.text('Thanks'), findsOneWidget);
  });

  testWidgets('a closed chat says how it ended and the next message starts a new one about the order', (tester) async {
    final fake = fakeApi((request) => request.method == 'POST'
        ? thread([{'id': 'n1', 'author': 'customer', 'body': 'Hello again', 'at': null}], status: 'waiting')
        : thread([
            {'id': 'm1', 'author': 'customer', 'body': 'Refund please', 'at': null},
            {'id': 'm2', 'author': 'system', 'body': 'closed:refund_given', 'at': null},
          ], status: 'closed', outcome: 'refund_given'));

    await tester.pumpWidget(MaterialApp(home: SupportChatScreen(api: fake.api, orderId: 'o-9', pollEvery: const Duration(hours: 1))));
    await tester.pumpAndSettle();

    expect(find.text('Chat closed: your payment is being given back'), findsOneWidget);
    expect(find.text('This chat is closed. Write again to start a new one.'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('support-chat-input')), 'Hello again');
    await tester.tap(find.byKey(const Key('support-chat-send')));
    await tester.pumpAndSettle();

    expect(jsonDecode(fake.sent.firstWhere((r) => r.method == 'POST').body), {'body': 'Hello again', 'order_id': 'o-9'});
  });

  testWidgets('an answer from support is shown as soon as it is announced', (tester) async {
    var lines = <Map<String, dynamic>>[{'id': 'm1', 'author': 'customer', 'body': 'Hi', 'at': null}];
    final fake = fakeApi((_) => thread(lines));

    await tester.pumpWidget(MaterialApp(home: SupportChatScreen(api: fake.api, pollEvery: const Duration(hours: 1))));
    await tester.pumpAndSettle();
    expect(SupportChatScreen.onChanged, isNotNull);

    lines = [...lines, {'id': 'm2', 'author': 'agent', 'body': 'Hello, how can I help?', 'at': null}];
    SupportChatScreen.onChanged!();
    await tester.pumpAndSettle();
    expect(find.text('Hello, how can I help?'), findsOneWidget);

    await tester.pumpWidget(const SizedBox());
    expect(SupportChatScreen.onChanged, isNull);
  });

  test('marketing agreement is its own setting, with when it last changed', () {
    final settings = NotificationSettings.fromJson(const {
      'order_updates': true,
      'offers': false,
      'offers_changed_at': '2026-12-01T09:00:00Z',
    });
    expect(settings.orderUpdates, isTrue);
    expect(settings.offers, isFalse);
    expect(settings.offersChangedAt, isNotNull);
    // Never assumed: no answer means no.
    expect(NotificationSettings.fromJson(const {}).offers, isFalse);
  });

  test('a campaign in the inbox keeps its picture only from an https address', () {
    final campaign = InboxNotification.fromJson(const {
      'id': 'n1', 'type': 'campaign', 'title': 'Hi', 'body': 'Free delivery', 'read': false,
      'created_at': '2026-12-12T10:00:00Z', 'data': {'image': 'https://cdn.example.com/a.jpg', 'campaign_message_id': 'cm-1'},
    });
    expect(campaign.isCampaign, isTrue);
    expect(campaign.imageUrl, 'https://cdn.example.com/a.jpg');
    final unsafe = InboxNotification.fromJson(const {'id': 'n2', 'type': 'campaign', 'data': {'image': 'http://x/a.jpg'}});
    expect(unsafe.imageUrl, isNull);
  });

  test('the chat words are in French', () {
    AppLocale.override = 'fr';
    expect(tr('Chat with support'), 'Discuter avec le support');
    expect(supportChatSystemLine('closed:credit_given'), 'Discussion terminée : des points ont été ajoutés à votre compte');
  });
}
