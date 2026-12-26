import 'package:driver/features/chat/chat_core.dart';
import 'package:flutter_test/flutter_test.dart';

/// Messages with the restaurant (owner request, Dec 2026): the same chat as
/// with the customer, on its own address, without "typing…".
void main() {
  test('reads the restaurant thread, never sends typing, and follows order_chat events', () async {
    final asked = <String>[];
    var reads = 0;
    Future<ChatAnswer> server(String method, String path, {Map<String, dynamic>? body, Map<String, String>? query}) async {
      asked.add('$method $path');
      if (method == 'GET') {
        reads++;
        return ChatAnswer.ok({
          'can_write': true,
          'other': {'role': 'restaurant', 'first_name': 'Gombe'},
          'quick_replies': [
            {'code': 'at_restaurant_now', 'text': "I'm at the restaurant"},
          ],
          'messages': [
            {'id': 1, 'from': 'restaurant', 'mine': false, 'text': 'Ready in 10 minutes', 'sent_at': '2026-12-26T10:00:00Z'},
          ],
        });
      }
      return const ChatAnswer.ok({'unread': 0});
    }

    final chat = ChatController(transport: server, path: '/driver/delivery/d-1/restaurant-chat', canType: false);
    await chat.open();

    expect(chat.otherName, 'Gombe');
    expect(chat.canWrite, isTrue);
    expect(chat.messages.single.text, 'Ready in 10 minutes');

    chat.typing();
    expect(asked.where((a) => a.endsWith('/typing')), isEmpty);

    chat.onEvent('order_chat.message', {'order_id': 'o-1'});
    await Future<void>.delayed(Duration.zero);
    expect(reads, 2);
    chat.dispose();
  });

  test('a customer the restaurant has not written to cannot write', () async {
    Future<ChatAnswer> server(String method, String path, {Map<String, dynamic>? body, Map<String, String>? query}) async =>
        const ChatAnswer.ok({'can_write': false, 'other': {'role': 'restaurant', 'first_name': 'Gombe'}, 'messages': []});

    final chat = ChatController(transport: server, path: '/customer/orders/o-1/restaurant-chat', canType: false);
    await chat.open();

    expect(chat.canWrite, isFalse);
    chat.dispose();
  });
}
