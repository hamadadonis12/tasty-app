import 'package:customer/widgets/help_sheet.dart';
import 'package:flutter_test/flutter_test.dart';

/// Help with an order (design benchmark, Dec 2026): a sentence for where
/// the order is, and WhatsApp with the order number typed.
void main() {
  test('a WhatsApp link only with a real number, digits only, with the order typed', () {
    expect(whatsappUri(null, 'TL-1'), isNull);
    expect(whatsappUri('  ', 'TL-1'), isNull);
    final uri = whatsappUri('+243 81 234 5678', 'TL-1042')!;
    expect(uri.host, 'wa.me');
    expect(uri.path, '/243812345678');
    expect(uri.queryParameters['text'], contains('TL-1042'));
    expect(whatsappUri('+243812345678', null)!.queryParameters['text'], isNotEmpty);
  });

  test('a sentence for each stage, none for an unknown one', () {
    expect(helpStatusLine('preparing'), 'The restaurant is preparing your order.');
    expect(helpStatusLine('picked_up'), 'Your driver is on the way.');
    expect(helpStatusLine('something_new'), isNull);
  });
}
