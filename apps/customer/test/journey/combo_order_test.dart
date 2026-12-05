import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/dish_details.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Meal deals in the basket and on the order (audit G-125).
///
/// A combo is one line at its bundle price. The order carries the combo's id
/// and nothing else about it, which is what the API's ComboPricer expects:
/// `{combo_id, quantity}`, no item id and no options.
void main() {
  const deal = ComboDto(
    id: 'combo-deal',
    name: 'Burger deal',
    priceCentimes: 900000,
    items: ['Cheese Burger EK', 'Fries'],
  );

  const burgerLab = Restaurant(
    id: 'r-burger',
    name: 'Burger Lab',
    cuisine: 'Burgers',
    district: 'Gombe',
    heroImage: '',
    rating: 4.5,
    reviewCount: 10,
    etaMinutes: 25,
    deliveryFee: 0,
    priceLevel: '',
    menu: [],
    branchId: 'branch-burger',
    assetKey: 'burger-lab',
    combos: [deal],
  );

  CartItem comboLine({int quantity = 1}) => CartItem(
        id: 'combo:${deal.id}',
        comboId: deal.id,
        name: deal.name,
        price: deal.priceCentimes / 100,
        image: '',
        quantity: quantity,
      );

  tearDown(() => CartController.instance.clear());

  group('the order line', () {
    test('a combo is sent as combo_id and quantity only', () {
      const line = CartLineRequest.combo(comboId: 'combo-deal', quantity: 2);

      expect(line.toJson(), {'combo_id': 'combo-deal', 'quantity': 2});
      expect(line.toJson().containsKey('item_id'), isFalse);
    });

    test('a dish still goes as item_id', () {
      const line = CartLineRequest(itemId: 'item-burger', quantity: 1);

      expect(line.toJson(), {'item_id': 'item-burger', 'quantity': 1});
    });
  });

  group('the basket', () {
    test('the same combo twice is one line of two', () {
      final cart = CartController.instance
        ..setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger')
        ..add(comboLine())
        ..add(comboLine());

      expect(cart.items, hasLength(1));
      expect(cart.items.single.quantity, 2);
      expect(cart.isOrderable, isTrue);
    });

    test('a combo survives the app being closed', () {
      final cart = CartController.instance
        ..setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger')
        ..add(comboLine());
      final saved = cart.basketToJson();

      cart.clear();
      cart.restoreBasket(saved);

      expect(cart.items.single.comboId, 'combo-deal');
      expect(cart.items.single.isOrderable, isTrue);
    });
  });

  group('checkout', () {
    late FakeBackend backend;
    late CustomerSession session;

    setUp(() async {
      backend = FakeBackend()..combos = [deal];
      session = await signedInSession(backend);
      CartController.instance
        ..clear()
        ..setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger', assetKey: 'burger-lab');
    });

    tearDown(teardownFakeBackend);

    test('a combo and a dish are priced and ordered together', () async {
      CartController.instance
        ..add(comboLine(quantity: 2))
        ..add(
          CartItem(
            id: FakeBackend.burger.id,
            menuItemId: FakeBackend.burger.id,
            name: FakeBackend.burger.name,
            price: FakeBackend.burger.priceCentimes / 100,
            image: '',
          ),
        );

      final checkout = CheckoutController(session: session);
      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.ready);
      // Two deals at their bundle price, plus one burger at its own.
      expect(checkout.quote!.subtotalCentimes, 2 * 900000 + 850000);

      expect(await checkout.place(), isTrue);

      final combo = backend.lastOrderLines.firstWhere((l) => l.isCombo);
      expect(combo.comboId, 'combo-deal');
      expect(combo.quantity, 2);
      expect(combo.toJson(), {'combo_id': 'combo-deal', 'quantity': 2});
      expect(backend.lastOrderLines.where((l) => !l.isCombo).single.itemId, 'item-burger');
    });

    test('a combo the branch no longer sells stops the order', () async {
      CartController.instance.add(comboLine());
      backend.combos = const [];

      final checkout = CheckoutController(session: session);
      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.failed);
      expect(checkout.failure!.code, ApiErrorCode.itemUnavailable);
      expect(checkout.failure!.message, contains('Burger deal'));
      expect(backend.calls, isNot(contains('validateCart')));
    });
  });

  group('the meal deals list', () {
    Future<void> pumpDeals(WidgetTester tester, {Restaurant restaurant = burgerLab}) async {
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: CombosSection(combos: restaurant.combos, restaurant: restaurant),
            ),
          ),
        ),
      );
    }

    testWidgets('Add puts the combo in the basket', (tester) async {
      await pumpDeals(tester);

      await tester.tap(find.byKey(const Key('add-combo-combo-deal')));
      await tester.pumpAndSettle();

      final cart = CartController.instance;
      expect(cart.items.single.comboId, 'combo-deal');
      expect(cart.items.single.price, 9000);
      expect(cart.branchId, 'branch-burger');
      expect(find.text('Burger deal added to your basket'), findsOneWidget);
    });

    testWidgets('a basket from another restaurant is not mixed in', (tester) async {
      CartController.instance
        ..setRestaurant(id: 'r-other', name: 'Nice Cream', branchId: 'branch-other')
        ..add(const CartItem(id: 'i-1', menuItemId: 'i-1', name: 'Sundae', price: 5, image: ''));

      await pumpDeals(tester);
      await tester.tap(find.byKey(const Key('add-combo-combo-deal')));
      await tester.pumpAndSettle();

      expect(find.text('Start a new basket?'), findsOneWidget);
      await tester.tap(find.byKey(const Key('keep-basket')));
      await tester.pumpAndSettle();

      expect(CartController.instance.restaurantId, 'r-other');
      expect(CartController.instance.items.single.name, 'Sundae');

      await tester.tap(find.byKey(const Key('add-combo-combo-deal')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('replace-basket')));
      await tester.pumpAndSettle();

      expect(CartController.instance.restaurantId, 'r-burger');
      expect(CartController.instance.items.single.comboId, 'combo-deal');
    });

    testWidgets('a closed restaurant shows its deals without an Add button', (tester) async {
      const closed = Restaurant(
        id: 'r-burger',
        name: 'Burger Lab',
        cuisine: 'Burgers',
        district: 'Gombe',
        heroImage: '',
        rating: 4.5,
        reviewCount: 10,
        etaMinutes: 25,
        deliveryFee: 0,
        priceLevel: '',
        menu: [],
        branchId: 'branch-burger',
        isOpen: false,
        combos: [deal],
      );

      await pumpDeals(tester, restaurant: closed);

      expect(find.text('Burger deal'), findsOneWidget);
      expect(find.byKey(const Key('add-combo-combo-deal')), findsNothing);
      expect(find.text('Closed now'), findsOneWidget);
    });
  });
}
