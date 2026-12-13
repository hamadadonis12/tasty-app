import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/widgets/dish_details.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Staging QA S4 (app part): a combo cost 90 000 FC for 54 000 FC of food
/// and the app showed no comparison. A deal now says what it saves, or what
/// the dishes cost separately when it saves nothing.
void main() {
  Map<String, dynamic> json({int price = 4800000, int? separate}) => {
        'id': 'c-1',
        'name': 'Lunch deal',
        'price_centimes': price,
        'items': [
          {'item_id': 'burger', 'name': 'Burger', 'quantity': 1},
          {'item_id': 'fries', 'name': 'Fries', 'quantity': 2},
        ],
        if (separate != null) 'separate_price_centimes': separate,
        if (separate != null) 'saving_centimes': separate > price ? separate - price : 0,
      };

  int? menu(String id) => const {'burger': 3000000, 'fries': 1200000}[id];

  group('the separate price', () {
    test('is the server\'s when it sends one', () {
      expect(ComboDto.fromJson(json(separate: 5400000)).separateTotal((_) => null), 5400000);
    });

    test('is added up from the menu when the server does not say', () {
      final combo = ComboDto.fromJson(json());
      expect(combo.parts, [('burger', 1), ('fries', 2)]);
      expect(combo.separateTotal(menu), 5400000);
    });

    test('is not guessed when a dish is not on the menu', () {
      expect(ComboDto.fromJson(json()).separateTotal((id) => id == 'burger' ? 3000000 : null), isNull);
    });
  });

  Future<void> pump(WidgetTester tester, ComboDto combo) => tester.pumpWidget(MaterialApp(
        home: Scaffold(body: CombosSection(combos: [combo])),
      ));

  testWidgets('a cheaper deal says what it saves', (tester) async {
    await pump(tester, ComboDto.fromJson(json(price: 4800000, separate: 5400000)));

    expect(find.text('Save 6 000 FC'), findsOneWidget);
    expect(find.byKey(const Key('combo-separate-c-1')), findsOneWidget);
  });

  testWidgets('a deal dearer than its dishes shows their price, and claims no saving', (tester) async {
    await pump(tester, ComboDto.fromJson(json(price: 9000000, separate: 5400000)));

    expect(find.byKey(const Key('combo-saving-c-1')), findsNothing);
    expect(find.text('Separately 54 000 FC'), findsOneWidget);
  });

  testWidgets('with nothing to compare, only the bundle price', (tester) async {
    await pump(tester, const ComboDto(id: 'c-1', name: 'Lunch deal', priceCentimes: 1000000, items: ['Burger']));

    expect(find.byKey(const Key('combo-separate-c-1')), findsNothing);
    expect(find.text('10 000 FC'), findsOneWidget);
  });
}
