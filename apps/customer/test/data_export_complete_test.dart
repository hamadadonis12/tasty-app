import 'package:customer/features/account/data_export.dart';
import 'package:flutter_test/flutter_test.dart';

/// Staging QA Q2: "Download my data" said "Everything TastyLife keeps" but
/// left out dietary preferences, privacy choices, signed-in devices and
/// notifications. Every category the server sends is now shown.
void main() {
  final summary = DataExportSummary.fromJson(const {
    'exported_at': '2026-12-11T10:00:00+00:00',
    'profile': {'name': 'Grace Mbuyi', 'phone': '+243891234567', 'email': null},
    'addresses': [],
    'orders': [],
    'loyalty': [],
    'dietary_preferences': {'dietary': [], 'allergens': ['milk']},
    'consents': [
      {'purpose': 'marketing_sms', 'given': true, 'version': '2026-12', 'source': 'settings', 'as': 'customer', 'at': '2026-12-10T09:00:00+00:00'},
    ],
    'notification_settings': {'order_updates': true, 'offers': false},
    'signed_in_devices': [
      {'name': 'Pixel 8', 'platform': 'android', 'signed_in_at': '2026-12-01T09:00:00+00:00', 'last_used_at': '2026-12-11T09:00:00+00:00', 'current': true},
    ],
    'push_devices': [
      {'platform': 'android', 'app': 'customer', 'language': 'fr', 'added_at': '2026-12-01T09:00:00+00:00', 'last_seen_at': null, 'removed_at': null},
    ],
    'notifications': [
      {'type': 'order', 'title': 'Your order is on its way', 'body': '...', 'read': false, 'at': '2026-12-11T08:00:00+00:00'},
    ],
    'favourites': ['Burger Lab'],
    'support_cases': [
      {'reference': 'TL-CASE01', 'topic': 'order_wrong', 'message': null, 'status': 'open', 'opened_at': '2026-12-11T08:00:00+00:00'},
    ],
    'ratings': [
      {'restaurant': 'Burger Lab', 'restaurant_score': 5, 'driver_score': null, 'comment': 'Hot and fast', 'at': null},
    ],
    'referral': {'code': 'GRACE7', 'friends_invited': 2},
  });

  Map<String, List<String>> bySection() => {for (final (h, lines) in summary.sections) h: lines};

  test('every stored category has its own section', () {
    final sections = bySection();

    expect(sections['Dietary preferences'], ['Milk']);
    expect(sections['Privacy choices']!.single, contains('Offers by SMS'));
    expect(sections['Privacy choices']!.single, contains('Agreed'));
    expect(sections['Notification settings'], ['Order updates: On', 'Offers: Off']);
    expect(sections['Signed-in devices']!.single, startsWith('Pixel 8 · This phone'));
    expect(sections['Phones that receive notifications']!.single, startsWith('Android'));
    expect(sections['Notifications']!.single, contains('Your order is on its way'));
    expect(sections['Notifications']!.single, contains('Not read'));
    expect(sections['Favourite restaurants'], ['Burger Lab']);
    expect(sections['Your ratings'], ['Burger Lab · 5/5 · Hot and fast']);
    expect(sections['Help requests']!.single, startsWith('TL-CASE01'));
    expect(sections['Invite a friend'], ['Your invite code: GRACE7', 'Friends who joined with it: 2']);
  });

  test('an empty category says "None" rather than disappearing', () {
    final empty = DataExportSummary.fromJson(const {'profile': {}});
    final sections = {for (final (h, lines) in empty.sections) h: lines};

    for (final heading in ['Dietary preferences', 'Privacy choices', 'Signed-in devices', 'Notifications']) {
      expect(sections[heading], ['None'], reason: heading);
    }
  });
}
