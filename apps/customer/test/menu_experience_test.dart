import 'package:customer/domain/models/branch_status.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/add_stepper.dart';
import 'package:customer/widgets/dish_photo.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The menu, HungerStation's way (plan §2.2, §2.3): add from the row, a bag
/// bar that says what is in it, the options over the menu, and a closed
/// restaurant that still takes an order for later.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() {
    installFakeNetworkImages();
    backend = FakeBackend();
    CartController.instance.clear();
  });

  tearDown(() {
    CartController.instance.clear();
    teardownFakeBackend();
  });

  Future<void> pump(WidgetTester tester, Widget child, {Size size = const Size(390, 2400), ThemeData? theme}) async {
    tester.view
      ..physicalSize = size
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(theme: theme ?? TastyTheme.lightTheme, home: child));
    await tester.pump(const Duration(milliseconds: 300));
  }

  /// Burger Lab as production builds it: the listing and its menu.
  Future<Restaurant> burgerLab() async {
    await guestBrowsingSession(backend);
    return (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
  }

  Finder textIn(Key key) => find.descendant(of: find.byKey(key), matching: find.byType(Text));

  group('add from the row (R1) and the bag bar (R2)', () {
    testWidgets('a dish with nothing to choose goes in with "+", then counts with − n +', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      // No bag bar while the bag is empty.
      expect(find.byKey(const Key('bag-bar')), findsNothing);

      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));

      expect(CartController.instance.items.single.menuItemId, 'item-wings');
      expect(tester.widget<Text>(find.byKey(const Key('count-item-wings'))).data, '1');
      expect(find.byKey(const Key('bag-bar')), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('bag-bar-count'))).data, '1');
      expect(find.textContaining('View bag'), findsOneWidget);

      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(CartController.instance.items.single.quantity, 2);
      expect(tester.widget<Text>(find.byKey(const Key('count-item-wings'))).data, '2');
      expect(tester.widget<Text>(find.byKey(const Key('bag-bar-total'))).data, '8 000 FC');

      await tester.tap(find.byKey(const Key('remove-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(CartController.instance.items.single.quantity, 1);

      await tester.tap(find.byKey(const Key('remove-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(CartController.instance.items, isEmpty);
      expect(find.byKey(const Key('count-item-wings')), findsNothing);
      expect(find.byKey(const Key('bag-bar')), findsNothing);
    });

    testWidgets('a dish with a choice to make opens its options instead', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      await tester.tap(find.byKey(const Key('add-item-burger')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('options-sheet')), findsOneWidget);
      expect(CartController.instance.items, isEmpty);
    });

    testWidgets('the bar says how much more avoids the small-order fee, and the server checks the total', (tester) async {
      backend.smallOrderThresholdByBranch['branch-burger'] = 1000000;
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));

      // 10 000 FC needed, 4 000 FC in the bag.
      expect(find.text('Add 6 000 FC more to avoid the small-order fee'), findsOneWidget);

      backend.calls.clear();
      await tester.pump(const Duration(milliseconds: 700));
      await tester.pump();
      expect(backend.calls, contains('validateCart'));

      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('bag-bar-hint')), findsNothing);
      await tester.pump(const Duration(seconds: 1));
    });

    testWidgets('no hint when the API sends no threshold', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('bag-bar-hint')), findsNothing);
      expect(find.textContaining('fee'), findsNothing);
      await tester.pump(const Duration(seconds: 1));
    });
  });

  group('the options sheet (O1-O4)', () {
    testWidgets('opens over the menu, adds with the choices, and closes (O1)', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      await tester.tap(find.byKey(const Key('menu-item-item-burger')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('options-sheet')), findsOneWidget);
      // The menu is still there, under it.
      expect(find.byType(RestaurantDetailScreen), findsOneWidget);

      await tester.tap(find.text('Medium'));
      await tester.pump();
      await tester.tap(find.byKey(const Key('customize-add')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('options-sheet')), findsNothing);
      final line = CartController.instance.items.single;
      expect(line.modifierIds, ['mod-medium']);
      expect(tester.widget<Text>(find.byKey(const Key('count-item-burger'))).data, '1');
    });

    testWidgets('dragged down, it closes without adding', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()), size: const Size(390, 844));

      await tester.tap(find.byKey(const Key('menu-item-item-burger')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('options-sheet')), findsOneWidget);

      await tester.drag(find.byKey(const Key('options-sheet')), const Offset(0, 500));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('options-sheet')), findsNothing);
      expect(CartController.instance.items, isEmpty);
    });

    test('a required group with one answer is chosen; the "+" adds it straight away (O3)', () {
      const dish = MenuItem(
        id: 'dish-bun',
        name: 'Lab Classic',
        description: '',
        price: 8500,
        image: '',
        modifiers: [
          ModifierGroup(id: 'g-bun', name: 'Bun', required: true, minSelect: 1, options: [ModifierOption(id: 'brioche', name: 'Brioche', priceDelta: 500)]),
          ModifierGroup(id: 'g-extra', name: 'Extras', multiSelect: true, options: [ModifierOption(id: 'cheese', name: 'Cheese')]),
        ],
      );
      expect(choicesNeeded(dish.modifiers.first), 1);
      expect(isOnlyChoice(dish.modifiers.first), isTrue);
      expect(needsOptions(dish), isFalse);
      final line = AddStepper.quickLine(dish);
      expect(line.modifierIds, ['brioche']);
      expect(line.price, 9000);
      expect(line.modifier, 'Brioche');
    });

    testWidgets('the single answer shows ticked on the sheet (O3)', (tester) async {
      const dish = MenuItem(
        id: 'dish-bun',
        name: 'Lab Classic',
        description: '',
        price: 8500,
        image: '',
        modifiers: [
          ModifierGroup(id: 'g-bun', name: 'Bun', required: true, minSelect: 1, options: [ModifierOption(id: 'brioche', name: 'Brioche')]),
        ],
      );
      await withFakeNetworkImages(() => pump(tester, const CustomizeOrderScreen(item: dish), size: const Size(390, 1400)));
      final group = tester.widget<RadioGroup<int>>(find.byType(RadioGroup<int>));
      expect(group.groupValue, 0);
      await tester.tap(find.byKey(const Key('customize-add')));
      await tester.pump();
      expect(CartController.instance.items.single.modifierIds, ['brioche']);
    });

    testWidgets('a full group greys the rest, and a tap on one turns "Choose up to" orange (O4)', (tester) async {
      const dish = MenuItem(
        id: 'dish-sauce',
        name: 'Fries',
        description: '',
        price: 3000,
        image: '',
        modifiers: [
          ModifierGroup(
            id: 'g-sauce',
            name: 'Sauces',
            multiSelect: true,
            maxSelect: 1,
            options: [ModifierOption(id: 'bbq', name: 'BBQ'), ModifierOption(id: 'mayo', name: 'Mayo')],
          ),
        ],
      );
      await withFakeNetworkImages(() => pump(tester, const CustomizeOrderScreen(item: dish), size: const Size(390, 1400)));
      final scheme = TastyTheme.lightTheme.colorScheme;
      Color? hintColour() => tester
          .widget<AnimatedDefaultTextStyle>(find.ancestor(of: find.byKey(const Key('group-hint-0')), matching: find.byType(AnimatedDefaultTextStyle)).first)
          .style
          .color;

      expect(find.text('Choose up to 1'), findsOneWidget);
      await tester.tap(find.text('BBQ'));
      await tester.pump();

      final mayo = tester.widget<CheckboxListTile>(find.ancestor(of: find.text('Mayo'), matching: find.byType(CheckboxListTile)));
      expect(mayo.onChanged, isNull);
      expect(hintColour(), scheme.onSurfaceVariant);

      await tester.tap(find.text('Mayo'));
      await tester.pump();
      expect(hintColour(), scheme.primary);

      await tester.pump(const Duration(milliseconds: 1100));
      expect(hintColour(), scheme.onSurfaceVariant);
    });

    testWidgets('a dish photo box is dark in dark mode (TL-028)', (tester) async {
      await pump(tester, const SizedBox(width: 120, height: 120, child: DishPhoto(path: '')), theme: TastyTheme.darkTheme);
      expect(find.byKey(const Key('dish-photo-dark')), findsOneWidget);

      await pump(tester, const SizedBox(width: 120, height: 120, child: DishPhoto(path: '')));
      expect(find.byKey(const Key('dish-photo-dark')), findsNothing);
    });
  });

  group('the restaurant page', () {
    testWidgets('the magnifier filters the menu by name as you type, and says when nothing matches (R3)', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()), size: const Size(390, 844));

      await tester.tap(find.byKey(const Key('menu-search')));
      await tester.pump();
      await tester.pump();
      expect(find.byKey(const Key('menu-search-field')), findsOneWidget);

      await tester.enterText(find.byKey(const Key('menu-search-field')), 'wing');
      await tester.pump();
      expect(find.text('Bone-in Wings'), findsOneWidget);
      expect(find.text('Cheese Burger EK'), findsNothing);

      await tester.enterText(find.byKey(const Key('menu-search-field')), 'pizza');
      await tester.pump();
      expect(find.text('No dish called "pizza" here'), findsOneWidget);

      await tester.tap(find.byKey(const Key('menu-search-close')));
      await tester.pump();
      expect(find.byKey(const Key('menu-search-field')), findsNothing);
      expect(find.text('Cheese Burger EK'), findsOneWidget);
    });

    testWidgets('the header says rating, time window and fee in one line; the rating opens its sheet (R5)', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 120);
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      final header = find.byKey(const Key('restaurant-header-facts'));
      expect(find.descendant(of: header, matching: find.text('4.6 (120)')), findsOneWidget);
      expect(find.descendant(of: header, matching: find.text('20–30 min')), findsOneWidget);
      expect(find.descendant(of: header, matching: find.text('Delivery 2 000 FC')), findsOneWidget);

      await tester.tap(find.descendant(of: header, matching: find.byKey(const Key('restaurant-rating'))));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('rating-sheet')), findsOneWidget);
      expect(find.text('From 120 ratings'), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('rating-average'))).data, '4.6');
    });

    testWidgets('the most ordered dishes come first, under Popular (R4)', (tester) async {
      backend.popularItemIds = const ['item-wings'];
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      expect(find.text('Popular'), findsWidgets);
      // In Popular and in its own section.
      expect(find.text('Bone-in Wings'), findsNWidgets(2));
      final popularTop = tester.getTopLeft(find.text('Bone-in Wings').first).dy;
      expect(popularTop, lessThan(tester.getTopLeft(find.text('Cheese Burger EK')).dy));
    });

    testWidgets('no Popular section when the API sends none', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      expect(find.text('Popular'), findsNothing);
      expect(find.text('Bone-in Wings'), findsOneWidget);
    });

    testWidgets('closed, it keeps the menu open and offers to order for later (R7)', (tester) async {
      backend.stateByBranch['branch-burger'] = BranchStatus(BranchState.closed, opensAt: DateTime.now().add(const Duration(hours: 2)));
      backend.slots = DeliverySlots.fromJson(const {
        'enabled': true,
        'days': [
          {
            'date': '2026-12-12',
            'slots': [
              {'starts_at': '2026-12-12T17:00:00+00:00', 'local_time': '18:00'},
            ],
          },
        ],
      });
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      await tester.pump();

      expect(find.byKey(const Key('branch-state-banner')), findsOneWidget);
      expect(find.text('Bone-in Wings'), findsOneWidget);
      expect(find.byKey(const Key('add-item-wings')), findsNothing);

      await tester.tap(find.byKey(const Key('restaurant-schedule')));
      await tester.pump();
      expect(find.byKey(const Key('restaurant-scheduling')), findsOneWidget);

      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));
      expect(CartController.instance.items.single.menuItemId, 'item-wings');
      await tester.pump(const Duration(seconds: 1));
    });

    testWidgets('closed with no time for later: no schedule button, no "+"', (tester) async {
      backend.stateByBranch['branch-burger'] = BranchStatus(BranchState.closed, opensAt: DateTime.now().add(const Duration(hours: 2)));
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      await tester.pump();

      expect(find.byKey(const Key('restaurant-schedule')), findsNothing);
      expect(find.byKey(const Key('add-item-wings')), findsNothing);
    });

    testWidgets('the photo fades into the page colour in dark mode (TL-028)', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()), theme: TastyTheme.darkTheme);
      final fade = tester.widget<DecoratedBox>(find.byKey(const Key('restaurant-hero-fade')));
      final gradient = (fade.decoration as BoxDecoration).gradient! as LinearGradient;
      expect(gradient.colors.last, TastyTheme.darkScheme.surface.withValues(alpha: 0.8));
    });

    testWidgets('lays out at 320 px wide with text at 200%', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 120);
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      backend.smallOrderThresholdByBranch['branch-burger'] = 5000000;
      final restaurant = await burgerLab();
      tester.view
        ..physicalSize = const Size(320, 2400)
        ..devicePixelRatio = 1.0;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: MediaQuery(
          data: const MediaQueryData(size: Size(320, 2400), textScaler: TextScaler.linear(2.0)),
          child: RestaurantDetailScreen(restaurant: restaurant),
        ),
      ));
      await tester.pump(const Duration(milliseconds: 300));
      await tester.tap(find.byKey(const Key('add-item-wings')));
      await tester.pump(const Duration(milliseconds: 300));

      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('bag-bar')), findsOneWidget);
      expect(textIn(const Key('bag-bar-hint')), findsOneWidget);
      await tester.pump(const Duration(seconds: 1));
    });
  });
}
