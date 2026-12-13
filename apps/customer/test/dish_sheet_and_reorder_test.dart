import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/reorder.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Staging QA R13: no "Order again" on the tester's past orders (they were
/// cancelled), Back threw away the dish options without asking, and
/// "Please choose How would you like it cooked?" read oddly.
void main() {
  const item = MenuItem(
    id: 'item-1',
    name: 'Lab Classic',
    description: '',
    price: 8500,
    image: '',
    modifiers: [
      ModifierGroup(
        id: 'g-cook',
        name: 'How would you like it cooked?',
        required: true,
        minSelect: 1,
        options: [ModifierOption(id: 'medium', name: 'Medium'), ModifierOption(id: 'well', name: 'Well done')],
      ),
    ],
  );

  Future<NavigatorState> open(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    CartController.instance.clear();
    addTearDown(CartController.instance.clear);
    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: TextButton(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const CustomizeOrderScreen(item: item))),
                child: const Text('Open'),
              ),
            ),
          ),
        ),
      ));
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();
    });
    return tester.state<NavigatorState>(find.byType(Navigator));
  }

  group('leaving the dish options', () {
    testWidgets('with nothing chosen, Back simply closes', (tester) async {
      final navigator = await open(tester);

      await navigator.maybePop();
      await tester.pumpAndSettle();

      expect(find.byType(CustomizeOrderScreen), findsNothing);
      expect(find.byKey(const Key('options-discard-dialog')), findsNothing);
    });

    testWidgets('with a choice made, Back asks first; "Keep choosing" keeps it', (tester) async {
      final navigator = await open(tester);
      await tester.tap(find.text('Medium'));
      await tester.pump();

      await navigator.maybePop();
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('options-discard-dialog')), findsOneWidget);

      await tester.tap(find.byKey(const Key('options-keep-choosing')));
      await tester.pumpAndSettle();
      expect(find.byType(CustomizeOrderScreen), findsOneWidget);

      // The choice is still there: Add takes it.
      await tester.tap(find.byKey(const Key('customize-add')));
      await tester.pumpAndSettle();
      expect(CartController.instance.items.single.modifierIds, ['medium']);
    });

    testWidgets('"Discard" closes without adding', (tester) async {
      final navigator = await open(tester);
      await tester.tap(find.text('Well done'));
      await tester.pump();

      await navigator.maybePop();
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('options-discard')));
      await tester.pumpAndSettle();

      expect(find.byType(CustomizeOrderScreen), findsNothing);
      expect(CartController.instance.items, isEmpty);
    });

    testWidgets('Add closes without asking', (tester) async {
      await open(tester);
      await tester.tap(find.text('Medium'));
      await tester.pump();
      await tester.tap(find.byKey(const Key('customize-add')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('options-discard-dialog')), findsNothing);
      expect(find.byType(CustomizeOrderScreen), findsNothing);
      expect(CartController.instance.items.single.modifierIds, ['medium']);
    });

    testWidgets('a missing choice is asked for in plain words under its question', (tester) async {
      await open(tester);
      await tester.tap(find.byKey(const Key('customize-add')));
      await tester.pump();

      expect(find.text('Choose one to continue'), findsOneWidget);
      expect(find.textContaining('Please choose How'), findsNothing);
      await tester.pump(const Duration(seconds: 1));
    });
  });

  test('"Order again" is offered on delivered and cancelled orders, not on one still going', () {
    CustomerOrder order(String status, {List<OrderLine> items = const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1000000, lineTotalCentimes: 1000000)]}) =>
        CustomerOrder(id: 'o', reference: 'TL-1', status: status, isActive: status == 'preparing', totalCentimes: 1000000, itemCount: 1, items: items);

    expect(canOrderAgain(order('delivered')), isTrue);
    expect(canOrderAgain(order('cancelled')), isTrue);
    expect(canOrderAgain(order('preparing')), isFalse);
    expect(canOrderAgain(order('cancelled', items: const [])), isFalse);
  });
}
