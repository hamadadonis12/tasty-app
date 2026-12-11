import 'package:customer/models/menu_item.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';
import '_fake_network_images.dart';

/// "Anything the kitchen should know?" (HungerStation plan O5): a note on a
/// dish travels with its line to the kitchen, and makes a line of its own.
void main() {
  CartItem burger({String? notes, int quantity = 1}) => CartItem(
        id: 'item-burger',
        menuItemId: 'item-burger',
        name: 'Cheese Burger',
        price: 8500,
        image: '',
        quantity: quantity,
        notes: notes,
      );

  setUp(CartController.instance.clear);
  tearDown(CartController.instance.clear);

  group('in the bag', () {
    test('a note makes a line of its own; the same note adds to it', () {
      final cart = CartController.instance;
      cart.add(burger());
      cart.add(burger(notes: 'No onions'));
      cart.add(burger(notes: '  No onions '));

      expect(cart.items, hasLength(2));
      expect(cart.items.first.noteText, isNull);
      expect(cart.items.last.noteText, 'No onions');
      expect(cart.items.last.quantity, 2);
    });

    test('an empty note is no note', () {
      final cart = CartController.instance;
      cart.add(burger());
      cart.add(burger(notes: '   '));

      expect(cart.items.single.quantity, 2);
      expect(cart.items.single.noteText, isNull);
    });

    test('the note is kept when the bag is saved and read back', () {
      final line = CartItem.fromJson(burger(notes: 'Sauce on the side').toJson())!;
      expect(line.noteText, 'Sauce on the side');
      expect(line.copyWith(quantity: 3).noteText, 'Sauce on the side');
    });
  });

  test('checkout sends the note with its line', () async {
    final backend = FakeBackend();
    final session = await signedInSession(backend);
    addTearDown(teardownFakeBackend);

    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );
    CartController.instance.add(burger(notes: 'No onions'));

    final checkout = CheckoutController(session: session);
    await checkout.prepare();
    expect(await checkout.place(), isTrue);

    expect(backend.lastOrderLines.single.notes, 'No onions');
  });

  testWidgets('the options sheet takes a note and puts it on the line', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    const plain = MenuItem(id: 'item-2', name: 'Fries', description: '', price: 3000, image: '');

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const MaterialApp(home: CustomizeOrderScreen(item: plain)));
      await tester.pump();
    });

    final field = find.byKey(const Key('options-notes'));
    expect(field, findsOneWidget);
    expect(tester.widget<TextField>(field).maxLength, 140);

    await tester.enterText(field, 'Extra crispy please');
    await tester.tap(find.byKey(const Key('customize-add')));
    await tester.pumpAndSettle();

    expect(CartController.instance.items.single.noteText, 'Extra crispy please');
  });

  testWidgets('editing a line shows its note', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    const plain = MenuItem(id: 'item-2', name: 'Fries', description: '', price: 3000, image: '');
    const line = CartItem(id: 'item-2', menuItemId: 'item-2', name: 'Fries', price: 3000, image: '', notes: 'No salt');
    CartController.instance.add(line);

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(home: CustomizeOrderScreen(item: plain, editLine: CartController.instance.items.single)));
      await tester.pump();
    });

    expect(find.text('No salt'), findsOneWidget);
  });
}
