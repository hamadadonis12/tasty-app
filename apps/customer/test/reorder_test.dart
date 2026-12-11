import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/reorder.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// "Reorder" puts the same dishes and options back in the bag, from today's
/// menu, and says what it could not (TL-060).
void main() {
  setUp(() => CartController.instance.clear());
  tearDown(() {
    CartController.instance.clear();
    teardownFakeBackend();
  });

  test('the same dishes and options go in; what is gone is named', () async {
    await guestBrowsingSession(FakeBackend());
    final restaurant = (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
    CartController.instance.setRestaurant(id: restaurant.id, name: restaurant.name, branchId: restaurant.branchId);

    const order = CustomerOrder(
      id: 'o-1',
      reference: 'TL-1000',
      status: 'delivered',
      isActive: false,
      totalCentimes: 0,
      itemCount: 4,
      items: [
        OrderLine(
          itemId: 'item-burger',
          name: 'Cheese Burger EK',
          quantity: 2,
          unitPriceCentimes: 0,
          lineTotalCentimes: 0,
          modifiers: [
            PricedModifier(id: 'mod-well', name: 'Well done', priceDeltaCentimes: 0),
            PricedModifier(id: 'mod-bacon', name: 'Bacon', priceDeltaCentimes: 200000),
          ],
        ),
        OrderLine(itemId: 'item-gone', name: 'Old special', quantity: 1, unitPriceCentimes: 0, lineTotalCentimes: 0),
        OrderLine(
          itemId: 'item-burger',
          name: 'Cheese Burger EK',
          quantity: 1,
          unitPriceCentimes: 0,
          lineTotalCentimes: 0,
          modifiers: [PricedModifier(id: 'mod-removed', name: 'Truffle', priceDeltaCentimes: 0)],
        ),
      ],
    );

    final outcome = reorderInto(CartController.instance, order, restaurant);

    expect(outcome.added, 2);
    expect(outcome.missing, ['Old special', 'Cheese Burger EK']);
    final line = CartController.instance.items.single;
    expect(line.menuItemId, 'item-burger');
    expect(line.modifierIds, ['mod-well', 'mod-bacon']);
    expect(line.quantity, 2);
    // Today's price: 8 500 + 2 000 for the bacon.
    expect(line.price, 10500);
    expect(line.modifier, 'Well done, Bacon');
    expect(CartController.instance.isOrderable, isTrue);
  });
}
