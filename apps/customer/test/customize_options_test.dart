import 'package:customer/models/menu_item.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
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

  testWidgets('optional choices start empty and minimums are checked before Add', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const MaterialApp(home: CustomizeOrderScreen(item: item)));
      await tester.pump();
    });

    // The optional drink is not chosen (and not charged) for the customer.
    final drink = tester.widget<RadioListTile<int>>(
      find.ancestor(of: find.text('Cola'), matching: find.byType(RadioListTile<int>)),
    );
    expect(drink.toggleable, isTrue);

    // A required multiple choice is labelled required, and Add says what is missing.
    expect(find.text('Choose Sauces'), findsOneWidget);
    final add = tester.widget<FilledButton>(find.byKey(const Key('customize-add')));
    expect(add.onPressed, isNull);

    await tester.tap(find.text('BBQ'));
    await tester.tap(find.text('Mayo'));
    await tester.pump();

    expect(find.text('Choose Sauces'), findsNothing);
    expect(tester.widget<FilledButton>(find.byKey(const Key('customize-add'))).onPressed, isNotNull);
  });
}
