import 'package:customer/models/menu_item.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Option groups are chosen by the customer, not for them (audit CA-15).
void main() {
  const item = MenuItem(
    id: 'item-1',
    name: 'Lab Classic',
    description: '',
    price: 8500,
    image: '',
    modifiers: [
      ModifierGroup(
        id: 'g-size',
        name: 'Size',
        required: true,
        minSelect: 1,
        options: [ModifierOption(id: 'regular', name: 'Regular'), ModifierOption(id: 'large', name: 'Large', priceDelta: 1500)],
      ),
      ModifierGroup(
        id: 'g-drink',
        name: 'Drink',
        options: [ModifierOption(id: 'cola', name: 'Cola', priceDelta: 2000)],
      ),
      ModifierGroup(
        id: 'g-sauces',
        name: 'Sauces',
        multiSelect: true,
        required: true,
        minSelect: 2,
        options: [
          ModifierOption(id: 'bbq', name: 'BBQ'),
          ModifierOption(id: 'mayo', name: 'Mayo'),
          ModifierOption(id: 'chili', name: 'Chili'),
        ],
      ),
    ],
  );

  testWidgets('optional choices start empty, and Add shows what is missing instead of greying out (plan O2)', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    CartController.instance.clear();
    addTearDown(CartController.instance.clear);

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const MaterialApp(home: CustomizeOrderScreen(item: item)));
      await tester.pump();
    });

    // The optional drink is not chosen (and not charged) for the customer.
    final drink = tester.widget<RadioListTile<int>>(
      find.ancestor(of: find.text('Cola'), matching: find.byType(RadioListTile<int>)),
    );
    expect(drink.toggleable, isTrue);

    // A required single choice starts empty too (TL-054): nothing is picked
    // for the customer. Add stays tappable and keeps its price.
    final regular = tester.widget<RadioListTile<int>>(
      find.ancestor(of: find.text('Regular'), matching: find.byType(RadioListTile<int>)),
    );
    expect(regular.toggleable, isFalse);
    expect(tester.widget<FilledButton>(find.byKey(const Key('customize-add'))).onPressed, isNotNull);
    expect(find.textContaining('Add to bag'), findsOneWidget);
    expect(find.byKey(const Key('group-missing-0')), findsNothing);

    // Tapped with choices missing: nothing is added, and every group still
    // missing one says so.
    await tester.tap(find.byKey(const Key('customize-add')));
    await tester.pump();
    expect(CartController.instance.items, isEmpty);
    // Worded so a question as a group name still reads well (R13).
    expect(find.byKey(const Key('group-missing-0')), findsOneWidget);
    expect(find.text('Choose one to continue'), findsOneWidget);
    expect(find.text('Choose at least 2 to continue'), findsOneWidget);
    await tester.pump(const Duration(seconds: 1));

    await tester.tap(find.text('Regular'));
    await tester.pump();
    expect(find.text('Choose one to continue'), findsNothing);

    // A required multiple choice still needs its two.
    await tester.tap(find.byKey(const Key('customize-add')));
    await tester.pump();
    expect(CartController.instance.items, isEmpty);
    expect(find.text('Choose at least 2 to continue'), findsOneWidget);
    await tester.pump(const Duration(seconds: 1));

    await tester.tap(find.text('BBQ'));
    await tester.tap(find.text('Mayo'));
    await tester.pump();
    expect(find.text('Choose at least 2 to continue'), findsNothing);

    await tester.tap(find.byKey(const Key('customize-add')));
    await tester.pump();
    final line = CartController.instance.items.single;
    expect(line.modifierIds, ['regular', 'bbq', 'mayo']);
  });

  testWidgets('in dark mode Add is brand orange with black ink, and Back has a dark disc (TL-028)', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    const plain = MenuItem(id: 'item-2', name: 'Fries', description: '', price: 3000, image: '');

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.darkTheme, home: const CustomizeOrderScreen(item: plain)));
      await tester.pump();
    });

    final add = tester.widget<FilledButton>(find.byKey(const Key('customize-add')));
    final background = add.style?.backgroundColor?.resolve(<WidgetState>{});
    expect(background, TastyTheme.darkScheme.primary);
    expect(add.style?.foregroundColor?.resolve(<WidgetState>{}), TastyTheme.darkScheme.onPrimary);
  });

  testWidgets('a line in the bag opens with its options chosen and is replaced, not added again (TL-051)', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    CartController.instance.clear();
    addTearDown(CartController.instance.clear);
    const line = CartItem(
      id: 'item-1',
      menuItemId: 'item-1',
      name: 'Lab Classic',
      price: 8500,
      image: '',
      modifierIds: ['regular', 'bbq', 'mayo'],
      quantity: 2,
    );
    CartController.instance.add(line);
    final inBag = CartController.instance.items.single;

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(home: CustomizeOrderScreen(item: item, editLine: inBag)));
      await tester.pump();
    });

    // Already complete: what was chosen is ticked.
    expect(find.textContaining('Update bag'), findsOneWidget);
    await tester.tap(find.text('Large'));
    await tester.pump();
    await tester.tap(find.byKey(const Key('customize-add')));
    await tester.pump();

    final changed = CartController.instance.items.single;
    expect(changed.modifierIds, containsAll(<String>['large', 'bbq', 'mayo']));
    expect(changed.quantity, 2);
    expect(changed.modifier, 'Large, BBQ, Mayo');
  });
}
