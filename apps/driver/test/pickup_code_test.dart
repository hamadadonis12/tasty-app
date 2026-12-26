import 'package:flutter_test/flutter_test.dart';

import 'support/fixtures.dart';

/// The pickup code (restaurant portal redesign): the driver shows it at the
/// counter and the restaurant checks it against its order page.
void main() {
  test('the code is read while the driver is on the way to the restaurant', () {
    expect(deliveryFixture(stage: 'atRestaurant').pickupCode, '4821');
  });

  test('there is no code once the food is collected', () {
    expect(deliveryFixture(stage: 'toCustomer').pickupCode, isNull);
  });
}
