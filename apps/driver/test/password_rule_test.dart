import 'package:driver/features/signup/signup_screen.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('the app asks for the same password rule as the server', () {
    expect(strongEnough(null), isFalse);
    expect(strongEnough('short1'), isFalse);
    expect(strongEnough('onlyletterslong'), isFalse);
    expect(strongEnough('123456789012'), isFalse);
    expect(strongEnough('kitchen-open-2026'), isTrue);
  });
}
