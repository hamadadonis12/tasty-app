import 'package:customer/domain/models/checkout_models.dart';
import 'package:flutter_test/flutter_test.dart';

/// Staging QA R7: wrong discount codes were never slowed down. The server
/// now makes an account wait after a few; the app says how long and does
/// not offer "Apply" meanwhile.
void main() {
  final now = DateTime(2026, 12, 13, 10);

  test('a refusal for too many wrong codes carries the wait', () {
    final preview = DiscountPreview.fromJson(const {
      'code': 'GUESS9',
      'valid': false,
      'reason': 'too_many_attempts',
      'message': 'Too many wrong codes. Try again in 10 minutes.',
      'amount_minor': 0,
      'retry_after': 600,
    }, now: now);

    expect(preview.isWaiting(now), isTrue);
    expect(preview.minutesLeft(now), 10);
    expect(preview.minutesLeft(now.add(const Duration(minutes: 9, seconds: 30))), 1);
    expect(preview.isWaiting(now.add(const Duration(minutes: 10))), isFalse);
    expect(preview.minutesLeft(now.add(const Duration(minutes: 11))), 0);
  });

  test('any other refusal, or an older server, has no wait', () {
    final unknown = DiscountPreview.fromJson(const {'code': 'BOGUS', 'valid': false, 'reason': 'unknown', 'amount_minor': 0, 'retry_after': null}, now: now);
    final older = DiscountPreview.fromJson(const {'code': 'BOGUS', 'valid': false, 'reason': 'unknown', 'amount_minor': 0}, now: now);

    expect(unknown.isWaiting(now), isFalse);
    expect(older.retryAt, isNull);
  });
}
