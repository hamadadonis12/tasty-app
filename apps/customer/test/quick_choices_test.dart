import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:flutter_test/flutter_test.dart';

/// "1,000+ orders" on a dish and its most chosen option sets (Home 2027).
void main() {
  test('a dish reads its round order count and its quick choices from the menu', () {
    final dto = MenuItemDto.fromJson(const {
      'id': 'dish-1',
      'name': 'Classic Combo',
      'price_centimes': 2899000,
      'order_count': 1000,
      'quick_choices': [
        {'modifier_ids': ['fries', 'cola'], 'order_count': 200},
        {'modifier_ids': ['fries'], 'order_count': null},
        {'modifier_ids': []},
      ],
      'modifier_groups': [],
    });

    expect(dto.orderCount, 1000);
    expect(dto.quickChoices, hasLength(2));
    expect(dto.quickChoices.first.modifierIds, ['fries', 'cola']);
    expect(dto.quickChoices.last.orderCount, isNull);

    final item = CatalogueAssembler.menuItem(dto, 'Value meals', 'burger-lab');
    expect(item.orderCount, 1000);
    expect(item.quickChoices.first.modifierIds, ['fries', 'cola']);
  });

  test('a menu without the new fields has neither', () {
    final dto = MenuItemDto.fromJson(const {'id': 'd', 'name': 'Tea', 'price_centimes': 100000});
    expect(dto.orderCount, isNull);
    expect(dto.quickChoices, isEmpty);
  });

  test('the count is grouped by thousands', () {
    expect(orderCountLabel(20), '20+ orders');
    expect(orderCountLabel(1000), '1 000+ orders');
  });

  test('a crossed-out price is read and shown only above the price', () {
    final dto = MenuItemDto.fromJson(const {
      'id': 'd', 'name': 'Combo', 'price_centimes': 2899000, 'compare_at_centimes': 4142000,
    });
    expect(dto.compareAtCentimes, 4142000);
    final item = CatalogueAssembler.menuItem(dto, 'Value meals', 'burger-lab');
    expect(item.wasPrice, 41420);
    expect(item.hasWasPrice, isTrue);

    final none = CatalogueAssembler.menuItem(
      MenuItemDto.fromJson(const {'id': 'd', 'name': 'Tea', 'price_centimes': 100000}),
      'Drinks',
      'burger-lab',
    );
    expect(none.wasPrice, isNull);
    expect(none.hasWasPrice, isFalse);
  });

  test('"often ordered with" ids are read from the menu and kept on the dish', () {
    final dto = MenuItemDto.fromJson(const {
      'id': 'd', 'name': 'Burger', 'price_centimes': 1200000, 'often_with': ['fries', 'cola', 7],
    });
    expect(dto.oftenWith, ['fries', 'cola']);
    final item = CatalogueAssembler.menuItem(dto, 'Burgers', 'burger-lab');
    expect(item.oftenWith, ['fries', 'cola']);
    expect(MenuItemDto.fromJson(const {'id': 'x', 'name': 'Tea', 'price_centimes': 1}).oftenWith, isEmpty);
  });
}
