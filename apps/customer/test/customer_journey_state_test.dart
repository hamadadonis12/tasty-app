import 'package:customer/models/restaurant.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// STATE INTEGRATION for the customer demo journey — not an end-to-end UI
/// test. It drives the controllers and models directly and asserts the data
/// flows correctly across the whole journey; it does **not** tap through the
/// real interface. UI-level coverage lives in restaurant_catalog_images_test
/// (card navigation), reset_demo_test (Settings → reset → onboarding) and the
/// layout harness.
///
/// Path covered at the state layer: Onboarding → Home → Search/Category →
/// Restaurant → Customisation → Cart → Checkout → Order success → Tracking →
/// Delivery → History/Reorder, with no backend.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() async {
    // resetDemo is async — it awaits the lock-screen card being cleared.
    await CartController.instance.resetDemo();
    AppState.instance.resetDemo();
  });

  tearDown(teardownFakeBackend);

  test('order data flows correctly across the whole journey', () async {
    final cart = CartController.instance;

    // — The address the customer saved is what the app delivers to. It lives
    // on the account now, not in a local field.
    await signedInSession(FakeBackend(), addressLine: '77 Avenue Kasa-Vubu');
    expect(AppState.instance.addressLine, '77 Avenue Kasa-Vubu');

    // — Search / category: the catalogue is browsable by tag.
    final burgers = RestaurantCatalog.forTag('burgers');
    expect(burgers, isNotEmpty);

    // — Restaurant: pick one and read its own menu.
    final restaurant = RestaurantCatalog.byId('burger-lab');
    expect(restaurant.name, 'Burger Lab');
    expect(restaurant.menu, hasLength(7));

    // — Customisation: modifiers add to the line price.
    final item = restaurant.menu.first;
    expect(item.modifiers, isNotEmpty);
    final extra = item.modifiers
        .expand((g) => g.options)
        .firstWhere((o) => o.priceDelta > 0);
    final unitPrice = item.price + extra.priceDelta;

    // — Cart.
    cart.setRestaurant(id: restaurant.id, name: restaurant.name);
    cart.add(CartItem(
      id: item.id,
      name: item.name,
      price: unitPrice,
      image: item.image,
      modifier: extra.name,
      quantity: 2,
    ));
    expect(cart.itemCount, 2);
    expect(cart.subtotal, closeTo(unitPrice * 2, 0.001));

    // — Checkout: places an order from local state only.
    final order = cart.placeOrder(
      deliveryFee: 2.00,
      serviceFee: 1.00,
      paymentLabel: 'Orange Money',
      tip: 1.00,
    );
    expect(order.orderId, startsWith('TL-'));
    expect(order.restaurantName, 'Burger Lab');
    expect(order.items.first.name, item.name);
    expect(order.verificationPin, hasLength(4));
    expect(cart.items, isEmpty, reason: 'cart clears after checkout');

    // — Order success / tracking: the simulation drives the stages.
    expect(cart.activeOrder, isNotNull);
    expect(cart.simStage, 'placed');
    cart.jumpSimToProgress(0.20);
    expect(cart.simStage, 'preparing');
    cart.jumpSimToProgress(0.50);
    expect(cart.simStage, 'outForDelivery');
    cart.jumpSimToProgress(0.95);
    expect(cart.simStage, 'arrived');

    // Each stage logged a notification the customer can see.
    expect(cart.notifications.where((n) => n.isOrderEvent).length,
        greaterThanOrEqualTo(3));

    // — Delivery completion moves it into history.
    final before = cart.pastOrders.length;
    cart.markActiveOrderReceived();
    expect(cart.activeOrder, isNull);
    expect(cart.pastOrders.length, before + 1);

    final recorded = cart.pastOrders.first;
    expect(recorded.restaurantName, 'Burger Lab');
    expect(recorded.deliveryAddress, '77 Avenue Kasa-Vubu',
        reason: 'the confirmed address must follow the order into history');

    // — Reorder: history puts the same items back in the cart.
    cart.clear();
    cart.setRestaurant(
        id: recorded.restaurantName, name: recorded.restaurantName);
    for (final i in recorded.items) {
      cart.add(i);
    }
    expect(cart.itemCount, 2);
    expect(cart.items.first.name, item.name);
  });

  test('order history fixtures are internally consistent', () {
    final catalogueNames =
        RestaurantCatalog.all.map((r) => r.name).toSet();
    for (final o in CartController.instance.pastOrders) {
      expect(catalogueNames.contains(o.restaurantName), isTrue,
          reason: '${o.orderId} references retired restaurant '
              '"${o.restaurantName}"');
      expect(o.image.startsWith('assets/restaurants/'), isTrue,
          reason: '${o.orderId} does not use local photography');

      // The photo must belong to the restaurant it claims.
      final r = RestaurantCatalog.all
          .firstWhere((x) => x.name == o.restaurantName);
      final own = {r.heroImage, ...r.menu.map((m) => m.image)};
      expect(own.contains(o.image), isTrue,
          reason: '${o.orderId} (${o.restaurantName}) shows ${o.image}, '
              'which belongs to another restaurant');
    }
  });

  test('reset demo returns everything to first-run state', () async {
    final cart = CartController.instance;
    cart.add(const CartItem(id: 'x', name: 'X', price: 5, image: ''));
    cart.placeOrder(
        deliveryFee: 1, serviceFee: 1, paymentLabel: 'Cash');
    await signedInSession(FakeBackend(), addressLine: 'Somewhere else');
    final seeded = 3;

    await cart.resetDemo();
    AppState.instance.resetDemo();

    expect(cart.items, isEmpty);
    expect(cart.activeOrder, isNull);
    expect(cart.pastOrders.length, seeded);
    expect(cart.loyaltyPoints, 12450);
    expect(cart.simStage, 'placed');
    // Resetting the demo does not restore a customer, because there is no
    // seeded customer any more - the address belonged to an account, and a
    // reset ends the session rather than inventing one.
    expect(AppState.instance.addressLine, 'Somewhere else');
  });
}
