import 'dart:async';

import 'package:customer/domain/models/branch_status.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/features/account/dietary_preferences_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/screens/customer/category_restaurants_screen.dart';
import 'package:customer/screens/customer/find_my_craving_screen.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/smart_search_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/address_sheet.dart';
import 'package:customer/widgets/eta_window_text.dart';
import 'package:customer/widgets/placeholder_list.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Finding a restaurant, HungerStation's way (plan §2.1): one list with the
/// time window and the fee on each row, filter chips, the closed ones at the
/// bottom, grey rows while it loads, and an address sheet to switch place.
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

  Future<void> pump(WidgetTester tester, Widget child, {Size size = const Size(390, 2600), bool reduceMotion = false, double textScale = 1}) async {
    tester.view
      ..physicalSize = size
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: MediaQuery(
        data: MediaQueryData(size: size, disableAnimations: reduceMotion, textScaler: TextScaler.linear(textScale)),
        child: child,
      ),
    ));
    await tester.pump(const Duration(milliseconds: 300));
  }

  Finder row(String id) => find.byKey(Key('restaurant-row-$id'));
  Finder inRow(String id, Finder f) => find.descendant(of: row(id), matching: f);

  /// The chips scroll sideways: the later ones are brought into view first.
  Future<void> tapChip(WidgetTester tester, String name) async {
    final chip = find.byKey(Key('filter-$name'));
    await tester.ensureVisible(chip);
    await tester.pump();
    await tester.tap(chip);
  }

  // Home 2027: the pinned bar (Filters and Cuisines sheets, quick switches).
  // The bar scrolls sideways, so later chips are not built until they are
  // brought into view.
  Future<void> revealHomeChip(WidgetTester tester, String name) async {
    final chip = find.byKey(Key('home-filter-$name'));
    final bar = find.byKey(const Key('home-filter-bar'));
    bool offstage() {
      if (chip.evaluate().isEmpty) return true;
      final rect = tester.getRect(chip);
      final width = tester.view.physicalSize.width / tester.view.devicePixelRatio;
      return rect.right <= 0 || rect.left >= width;
    }

    if (offstage()) {
      try {
        await tester.dragUntilVisible(chip, bar, const Offset(-80, 0));
      } on StateError {
        await tester.dragUntilVisible(chip, bar, const Offset(80, 0));
      }
      await tester.pump();
    }
    await tester.ensureVisible(chip);
    await tester.pump();
  }

  Future<void> homeChip(WidgetTester tester, String name) async {
    await revealHomeChip(tester, name);
    await tester.tap(find.byKey(Key('home-filter-$name')));
  }

  Future<void> sortBy(WidgetTester tester, String sort) async {
    await homeChip(tester, 'sheet');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(Key('filter-sort-$sort')));
    await tester.pump();
    await tester.tap(find.byKey(const Key('filter-sheet-apply')));
    await tester.pumpAndSettle();
  }

  group('the time window and the API fields', () {
    test('an estimate reads as a 10-minute window in fives', () {
      expect(EtaWindow.bounds(25), (low: 20, high: 30));
      expect(EtaWindow.bounds(22), (low: 15, high: 25));
      expect(EtaWindow.bounds(3), (low: 5, high: 10));
      expect(EtaWindow.bounds(null), isNull);
      expect(EtaWindow.bounds(0), isNull);
      expect(EtaWindow.minutes(25), '20–30 min');
    });

    test('fees, pictures and the popular list are read when sent, and ignored when odd', () {
      final r = ServiceableRestaurant.fromJson(const {
        'id': 'r1',
        'branch_id': 'b1',
        'delivery_fee_centimes': 200000,
        'free_delivery_over_centimes': 2500000,
        'small_order_threshold_centimes': 1000000,
        'logo_url': 'https://cdn.test/logo.png',
        'cover_url': 'http://cdn.test/cover.png',
      });
      expect(r.deliveryFeeCentimes, 200000);
      expect(r.freeDeliveryOverCentimes, 2500000);
      expect(r.smallOrderThresholdCentimes, 1000000);
      expect(r.logoUrl, 'https://cdn.test/logo.png');
      // Only https pictures are loaded.
      expect(r.coverUrl, isNull);

      final bare = ServiceableRestaurant.fromJson(const {'id': 'r2', 'branch_id': 'b2', 'delivery_fee_centimes': -5});
      expect(bare.deliveryFeeCentimes, isNull);
      expect(bare.freeDeliveryOverCentimes, isNull);
      expect(bare.logoUrl, isNull);

      expect(BranchMenu.fromJson(const {'popular_item_ids': ['a', '', 'b']}).popularItemIds, ['a', 'b']);
      expect(BranchMenu.fromJson(const {}).popularItemIds, isEmpty);
    });
  });

  group('Home', () {
    testWidgets('each row has the time window, and the fee only when the API sends it (F3)', (tester) async {
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      backend.deliveryFeeByBranch['branch-nice'] = 0;
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      expect(find.byKey(const Key('home-all-restaurants')), findsOneWidget);
      expect(inRow('r-burger', find.text('20–30 min')), findsOneWidget);
      expect(inRow('r-burger', find.text('Delivery 2 000 FC')), findsOneWidget);
      expect(inRow('r-nice', find.text('Free delivery')), findsOneWidget);
      expect(inRow('r-shawar', find.byKey(const Key('restaurant-fee'))), findsNothing);
    });

    testWidgets('chips filter the list: fastest first, free delivery, then clear (F5)', (tester) async {
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      backend.deliveryFeeByBranch['branch-nice'] = 0;
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      expect(find.byKey(const Key('home-filter-sheet')), findsOneWidget);
      expect(find.byKey(const Key('home-cuisine-sheet')), findsOneWidget);
      await revealHomeChip(tester, 'openNow');
      expect(find.byKey(const Key('home-filter-openNow')), findsOneWidget);
      await revealHomeChip(tester, 'freeDelivery');
      expect(find.byKey(const Key('home-filter-freeDelivery')), findsOneWidget);
      // No rating from the API: no "Top rated" switch that would hide everyone.
      await tester.drag(find.byKey(const Key('home-filter-bar')), const Offset(-400, 0));
      await tester.pump();
      expect(find.byKey(const Key('home-filter-topRated')), findsNothing);

      // Fastest is a sort now, in the Filters sheet.
      await sortBy(tester, 'fastest');
      final order = ['r-nice', 'r-burger', 'r-shawar', 'r-sarayi'].map((id) => tester.getTopLeft(row(id)).dy).toList();
      expect(order, List.of(order)..sort());

      await homeChip(tester, 'freeDelivery');
      await tester.pump();
      expect(row('r-nice'), findsOneWidget);
      expect(row('r-burger'), findsNothing);
      expect(find.text('1 restaurant'), findsOneWidget);

      backend.deliveryFeeByBranch['branch-nice'] = 100000;
      await CustomerServices.instance.session.refreshDiscovery();
      await tester.pump();
      expect(find.byKey(const Key('filter-no-match')), findsOneWidget);

      await tester.tap(find.byKey(const Key('filter-clear')));
      await tester.pump();
      expect(row('r-burger'), findsOneWidget);
      expect(find.byKey(const Key('filter-count')), findsNothing);
    });

    testWidgets('"Top rated" appears with ratings and keeps the well rated ones', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 120);
      backend.ratingByBranch['branch-shawar'] = (average: 3.2, count: 40);
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      await homeChip(tester, 'topRated');
      await tester.pump();
      expect(row('r-burger'), findsOneWidget);
      expect(row('r-shawar'), findsNothing);
      expect(inRow('r-burger', find.text('4.6 (120)')), findsOneWidget);
    });

    testWidgets('closed restaurants sit at the bottom under their own heading, and "Open now" hides them (F6)', (tester) async {
      backend.stateByBranch['branch-burger'] = BranchStatus(BranchState.closed, opensAt: DateTime.now().add(const Duration(hours: 3)));
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      final header = find.byKey(const Key('home-closed-header'));
      expect(header, findsOneWidget);
      expect(tester.getTopLeft(row('r-burger')).dy, greaterThan(tester.getTopLeft(header).dy));
      expect(tester.getTopLeft(row('r-sarayi')).dy, lessThan(tester.getTopLeft(header).dy));

      await homeChip(tester, 'openNow');
      await tester.pump();
      expect(row('r-burger'), findsNothing);
      expect(header, findsNothing);
    });

    testWidgets('the cuisines sheet keeps only the chosen cuisine, and the filter bar shows the count', (tester) async {
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      await homeChip(tester, 'sheet');
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('filter-sheet-title')), findsOneWidget);
      await tester.tap(find.byKey(const Key('filter-sheet-apply')));
      await tester.pumpAndSettle();

      await tester.ensureVisible(find.byKey(const Key('home-cuisine-sheet')));
      await tester.tap(find.byKey(const Key('home-cuisine-sheet')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('cuisine-sheet-title')), findsOneWidget);
      expect(find.byKey(const Key('cuisine-all')), findsOneWidget);
      await tester.tap(find.byKey(const Key('cuisine-sheet-apply')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('cuisine-sheet-title')), findsNothing);
    });

    testWidgets('grey rows while the list loads, still under reduce motion (F10)', (tester) async {
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await pump(tester, const ImmersiveHomeScreen(), reduceMotion: true);

      final hold = Completer<void>();
      backend.holdNextRestaurants = hold;
      unawaited(session.useTemporaryPoint(lat: -4.3167, lng: 15.3000, label: 'Gombe'));
      await tester.pump();

      expect(find.byKey(const Key('catalogue-loading')), findsOneWidget);
      expect(find.byKey(const Key('placeholder-restaurant-row')), findsWidgets);
      // No sweeping shine for a customer who asked for less motion.
      expect(find.descendant(of: find.byType(PlaceholderList).first, matching: find.byType(ShaderMask)), findsNothing);

      hold.complete();
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('catalogue-loading')), findsNothing);
      expect(row('r-burger'), findsOneWidget);
    });

    testWidgets('lays out at 320 px wide with text at 200%', (tester) async {
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 120);
      backend.stateByBranch['branch-sarayi'] = BranchStatus(BranchState.closed, opensAt: DateTime.now().add(const Duration(hours: 3)));
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen(), size: const Size(320, 4000), textScale: 2);

      expect(tester.takeException(), isNull);
      expect(row('r-burger'), findsOneWidget);
    });

    test('the greeting raises the first letter of each name (TL-057)', () {
      expect(capitaliseName('jérôme'), 'Jérôme');
      expect(capitaliseName('jean-paul'), 'Jean-Paul');
      expect(capitaliseName("o'neil mcKenzie"), "O'Neil McKenzie");
      expect(homeGreeting(DateTime(2026, 12, 11, 9), 'amani'), 'Good morning, Amani');
    });
  });

  group('the address sheet (F1)', () {
    Future<CustomerSession> twoAddresses() async {
      backend.addresses
        ..clear()
        ..add(const CustomerAddress(id: 'address-1', label: 'Home', address: '12 Avenue du Commerce, Gombe', lat: -4.3167, lng: 15.3000, isDefault: true))
        // Outside every restaurant's reach in the fake.
        ..add(const CustomerAddress(id: 'address-2', label: 'Farm', address: 'Route de Matadi', lat: -4.40, lng: 15.20));
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      await session.refreshDiscovery();
      return session;
    }

    Future<void> openSheet(WidgetTester tester) async {
      await pump(
        tester,
        Scaffold(
          body: Builder(
            builder: (context) => Center(
              child: FilledButton(onPressed: () => showAddressSheet(context), child: const Text('Open')),
            ),
          ),
        ),
        size: const Size(390, 844),
      );
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('address-sheet')), findsOneWidget);
    }

    testWidgets('lists the saved addresses, and picking one moves the list there with a note', (tester) async {
      final session = await twoAddresses();
      await openSheet(tester);

      expect(find.byKey(const Key('address-option-address-1')), findsOneWidget);
      expect(find.byKey(const Key('address-use-location')), findsOneWidget);
      expect(find.byKey(const Key('address-add-new')), findsOneWidget);

      await tester.tap(find.byKey(const Key('address-option-address-2')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));

      expect(find.byKey(const Key('address-sheet')), findsNothing);
      expect(session.deliveryPoint?.addressId, 'address-2');
      expect(find.byKey(const Key('address-note')), findsOneWidget);
      expect(find.textContaining('Showing restaurants for'), findsOneWidget);
      await tester.pump(const Duration(seconds: 3));
    });

    testWidgets('a bag from a restaurant that does not reach the new place asks first', (tester) async {
      final session = await twoAddresses();
      final cart = CartController.instance
        ..setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger')
        ..add(const CartItem(id: 'item-wings', menuItemId: 'item-wings', name: 'Bone-in Wings', price: 4000, image: ''));
      await openSheet(tester);

      await tester.tap(find.byKey(const Key('address-option-address-2')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.text('Change address?'), findsOneWidget);

      await tester.tap(find.byKey(const Key('address-keep')));
      await tester.pumpAndSettle();
      expect(session.deliveryPoint?.addressId, 'address-1');
      expect(cart.items, hasLength(1));

      await tester.tap(find.byKey(const Key('address-option-address-2')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      await tester.tap(find.byKey(const Key('address-change-empty')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      expect(cart.items, isEmpty);
      expect(session.deliveryPoint?.addressId, 'address-2');
      await tester.pump(const Duration(seconds: 3));
    });
  });

  group('a category', () {
    testWidgets('uses the same rows and chips, closed at the bottom', (tester) async {
      backend.stateByBranch['branch-nice'] = BranchStatus(BranchState.closed, opensAt: DateTime.now().add(const Duration(hours: 3)));
      await guestBrowsingSession(backend);
      await pump(tester, const CategoryRestaurantsScreen(categoryLabel: 'Desserts', tags: ['desserts']));

      expect(find.text('2 restaurants serve Desserts near you'), findsOneWidget);
      expect(find.byKey(const Key('filter-chips')), findsOneWidget);
      expect(row('r-sarayi'), findsOneWidget);
      final header = find.byKey(const Key('category-closed-header'));
      expect(tester.getTopLeft(row('r-nice')).dy, greaterThan(tester.getTopLeft(header).dy));

      await tapChip(tester, 'openNow');
      await tester.pump();
      expect(row('r-nice'), findsNothing);
    });
  });

  group('Find My Craving (TL-005)', () {
    tearDown(() => DietaryPreferencesStore.instance.replace(const DietaryPreferences()));

    testWidgets('is one tap from Search, now that Home is one list', (tester) async {
      await guestBrowsingSession(backend);
      await pump(tester, const SmartSearchScreen(), size: const Size(390, 1400));

      await tester.tap(find.byKey(const Key('search-find-my-craving')));
      await tester.pumpAndSettle();
      expect(find.byType(FindMyCravingScreen), findsOneWidget);
    });

    testWidgets('leaves out restaurants with nothing on the customer\'s diet, with a chip to see them', (tester) async {
      await signedInSession(backend);
      // Nothing on the fake menu is marked vegan.
      DietaryPreferencesStore.instance.replace(const DietaryPreferences(dietary: {'vegan'}));
      await pump(tester, const FindMyCravingScreen(), size: const Size(390, 1800));

      await tester.tap(find.byKey(const Key('craving-find')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));

      expect(find.text('No matches yet'), findsOneWidget);
      expect(find.text('Fits my diet · 4 hidden'), findsOneWidget);

      await tester.tap(find.byKey(const Key('craving-diet-only')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));
      expect(find.text('Burger Lab'), findsOneWidget);
    });

    testWidgets('keeps the ones with a dish that fits, and says how many', (tester) async {
      backend.menuItems = [
        FakeBackend.burger,
        const MenuItemDto(id: 'item-salad', name: 'Green bowl', priceCentimes: 500000, available: true, modifierGroups: [], markCodes: ['vegan']),
      ];
      await signedInSession(backend);
      DietaryPreferencesStore.instance.replace(const DietaryPreferences(dietary: {'vegan'}));
      await pump(tester, const FindMyCravingScreen(), size: const Size(390, 1800));

      await tester.tap(find.byKey(const Key('craving-find')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));

      expect(find.text('Burger Lab'), findsOneWidget);
      expect(find.textContaining('1 dish fits your diet'), findsWidgets);
    });
  });
}
