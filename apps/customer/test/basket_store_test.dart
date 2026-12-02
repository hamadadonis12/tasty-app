import 'package:customer/state/basket_store.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

/// The basket survives Android closing the app (audit CA-20).
void main() {
  tearDown(() => CartController.instance.clear());

  test('a saved basket comes back with its restaurant and options', () async {
    final memory = MemoryBasketPersistence();
    final cart = CartController.instance..clear();

    final store = BasketStore(store: memory);
    await store.attach(cart);

    cart.setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger');
    cart.add(const CartItem(
      id: 'item-burger',
      menuItemId: 'item-burger',
      modifierIds: ['mod-well'],
      name: 'Lab Classic',
      price: 8500,
      image: '',
      modifier: 'Well done',
      quantity: 2,
    ));
    await store.flush(cart);

    // The app is closed; a new one starts with an empty basket.
    cart.clear();
    await BasketStore(store: memory).attach(cart);

    expect(cart.items.single.name, 'Lab Classic');
    expect(cart.items.single.quantity, 2);
    expect(cart.items.single.modifierIds, ['mod-well']);
    expect(cart.branchId, 'branch-burger');
  });
}
