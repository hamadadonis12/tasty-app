import 'dart:async';
import 'dart:convert';

import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/browse_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/browse/browse_controller.dart';
import 'package:customer/features/browse/quick_add.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/home_personal_sections.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/offers_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/state/local_store.dart';
import 'package:customer/widgets/address_sheet.dart';
import 'package:customer/widgets/restaurant_facts.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Customer app close-out, "Browse & menu": add from the dish card, the
/// options sheet, the bag bar, the quick address sheet, Offers, the
/// personal Home (Your usual, favourites first, recent searches, Order
/// again), the kept restaurant list, and the fee on restaurant rows.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  /// A restaurant row as GET /customer/restaurants sends it.
  Map<String, dynamic> row(
    String slug, {
    int? fee,
    bool promoted = false,
    bool orderable = true,
    List<Map<String, dynamic>> offers = const [],
    int? minimum,
    int? threshold,
    int? smallFee,
    double? rating,
    int ratingCount = 0,
  }) =>
      {
        'id': 'r-$slug',
        'branch_id': 'branch-$slug',
        'slug': slug,
        'name': slug,
        'branch': 'Gombe',
        'is_open': orderable,
        'orderable': orderable,
        'promoted': promoted,
        'eta': 25,
        'currency': 'CDF',
        'rating': {'average': rating, 'count': ratingCount},
        'delivery_fee_centimes': fee,
        'free_delivery': fee == 0,
        'minimum_order_centimes': minimum,
        'small_order_threshold_centimes': threshold,
        'small_order_fee_centimes': smallFee,
        'offers': offers,
      };

  Map<String, dynamic> percentOffer(String code, int bps) => {
        'id': 'offer-$code',
        'code': code,
        'kind': 'percent',
        'percent_bps': bps,
        'currency': 'CDF',
        'min_subtotal_minor': 0,
        'max_discount_minor': null,
        'first_order_only': false,
        'ends_at': null,
        'saving_bps': bps,
      };

  Restaurant assembled(Map<String, dynamic> json) =>
      CatalogueAssembler.restaurant(ServiceableRestaurant.fromJson(json));

  Future<void> pump(WidgetTester tester, Widget child) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: child));
    await tester.pump();
  }

  Future<void> settle(WidgetTester tester, [int frames = 4]) async {
    for (var i = 0; i < frames; i++) {
      await tester.pump(const Duration(milliseconds: 300));
    }
  }

  setUp(() => CartController.instance.clear());
  tearDown(() {
    CartController.instance.clear();
    for (final id in CartController.instance.favoriteIds.toList()) {
      CartController.instance.toggleFavorite(id);
    }
    teardownFakeBackend();
  });

  group('what the API sends is read', () {
    test('a row carries its fee, minimum, small-order threshold and codes', () {
      final r = ServiceableRestaurant.fromJson(row(
        'burger-lab',
        fee: 200000,
        minimum: 500000,
        threshold: 1000000,
        smallFee: 50000,
        offers: [percentOffer('NOEL15', 1500), {'code': ''}],
      ));

      expect(r.deliveryFeeCentimes, 200000);
      expect(r.freeDelivery, isFalse);
      expect(r.minimumOrderCentimes, 500000);
      expect(r.smallOrderThresholdCentimes, 1000000);
      expect(r.smallOrderFeeCentimes, 50000);
      // An entry without a code has nothing to type at checkout: dropped.
      expect(r.offers.single.code, 'NOEL15');
      expect(r.offers.single.percentText, '15');
      expect(r.source, isNotNull);
    });

    test('an older API without the new fields says nothing about them', () {
      final r = ServiceableRestaurant.fromJson({
        'id': 'r-x',
        'branch_id': 'b-x',
        'name': 'X',
        'is_open': true,
        'orderable': true,
      });

      expect(r.deliveryFeeCentimes, isNull);
      expect(r.freeDelivery, isFalse);
      expect(r.offers, isEmpty);
      expect(deliveryFeeLabel(CatalogueAssembler.restaurant(r)), isNull);
    });

    test('a usual dish needs its item and branch ids', () {
      final dish = UsualDish.fromJson({
        'item_id': 'item-burger',
        'branch_id': 'branch-burger',
        'name': 'Cheese Burger EK',
        'restaurant': 'Burger Lab',
        'modifiers': [
          {'id': 'mod-well', 'name': 'Well done'},
        ],
        'quantity': 2,
        'times_ordered': 4,
      })!;

      expect(dish.modifierIds, ['mod-well']);
      expect(dish.modifierNames, ['Well done']);
      expect(dish.quantity, 2);
      expect(UsualDish.fromJson({'item_id': 'x'}), isNull);
    });

    test('the fee reads as "Delivery 2 000 FC" or "Free delivery"', () {
      expect(deliveryFeeLabel(assembled(row('a', fee: 200000))), 'Delivery 2 000 FC');
      expect(deliveryFeeLabel(assembled(row('b', fee: 0))), 'Free delivery');
      expect(offerLabel(StorefrontOffer.fromJson(percentOffer('X', 1250))!), '12.5% off');
    });
  });

  group('"+" on a dish (plan R1)', () {
    late Restaurant burgerLab;

    setUp(() async {
      installFakeNetworkImages();
      await guestBrowsingSession(FakeBackend());
      burgerLab = (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
    });

    MenuItem dish(String id) => burgerLab.menu.firstWhere((m) => m.id == id);

    test('only a required choice needs the sheet; optional extras do not', () {
      expect(needsChoices(dish('item-burger')), isTrue);
      expect(needsChoices(dish('item-wings')), isFalse);
    });

    test('a bag line is priced from today\'s menu with the options still on it', () {
      final line = cartLineFor(dish('item-burger'), modifierIds: ['mod-well', 'mod-bacon', 'mod-gone'], quantity: 2);

      expect(line.modifierIds, ['mod-well', 'mod-bacon']);
      expect(line.price, 10500);
      expect(line.quantity, 2);
      expect(choicesStillValid(dish('item-burger'), ['mod-well']), isTrue);
      // Missing the required group, or an option no longer on the dish.
      expect(choicesStillValid(dish('item-burger'), ['mod-bacon']), isFalse);
      expect(choicesStillValid(dish('item-burger'), ['mod-well', 'mod-gone']), isFalse);
    });

    testWidgets('a dish with no choice goes straight in and the card becomes a stepper', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: burgerLab));
      final add = find.byKey(const Key('add-item-wings'));
      await tester.ensureVisible(add);
      await tester.pump();

      await tester.tap(add);
      await settle(tester);

      expect(CartController.instance.itemCount, 1);
      expect(find.byKey(const Key('options-sheet')), findsNothing);
      expect(find.byKey(const Key('stepper-item-wings')), findsOneWidget);
      // The bag bar: the count and the total.
      expect(find.byKey(const Key('bag-bar')), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('bag-bar-count'))).data, '1');
      expect(tester.widget<Text>(find.byKey(const Key('bag-bar-total'))).data, '4 000 FC');

      await tester.tap(find.byKey(const Key('more-item-wings')));
      await settle(tester);
      expect(CartController.instance.itemCount, 2);
      expect(tester.widget<Text>(find.byKey(const Key('bag-bar-total'))).data, '8 000 FC');

      await tester.tap(find.byKey(const Key('less-item-wings')));
      await settle(tester);
      await tester.tap(find.byKey(const Key('less-item-wings')));
      await settle(tester);
      expect(CartController.instance.itemCount, 0);
      expect(find.byKey(const Key('add-item-wings')), findsOneWidget);
      expect(find.byKey(const Key('bag-bar')), findsNothing);
    });

    testWidgets('a dish with a required choice opens the sheet, and Add points at what is missing', (tester) async {
      await pump(tester, RestaurantDetailScreen(restaurant: burgerLab));
      final add = find.byKey(const Key('add-item-burger'));
      await tester.ensureVisible(add);
      await tester.pump();

      await tester.tap(add);
      await settle(tester);
      expect(find.byKey(const Key('options-sheet')), findsOneWidget);

      // Add is tappable with nothing chosen, and says what to choose.
      await tester.tap(find.byKey(const Key('options-add')));
      await settle(tester);
      expect(find.text('Please choose How would you like it cooked?'), findsOneWidget);
      expect(CartController.instance.itemCount, 0);

      await tester.tap(find.byKey(const Key('option-group-cooked-1')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('options-add')));
      await settle(tester);

      expect(find.byKey(const Key('options-sheet')), findsNothing);
      final line = CartController.instance.items.single;
      expect(line.menuItemId, 'item-burger');
      expect(line.modifierIds, ['mod-well']);
    });

    testWidgets('under the minimum the bag bar says how much more is needed (plan R2)', (tester) async {
      teardownFakeBackend();
      await guestBrowsingSession(FakeBackend()..minimumOrderCentimes = 1000000);
      final withMinimum = (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
      expect(withMinimum.minimumOrderCentimes, 1000000);

      await pump(tester, RestaurantDetailScreen(restaurant: withMinimum));
      final add = find.byKey(const Key('add-item-wings'));
      await tester.ensureVisible(add);
      await tester.pump();
      await tester.tap(add);
      await settle(tester);

      expect(find.text('Add 6 000 FC more to order'), findsOneWidget);
    });
  });

  group('the quick address sheet (plan F1)', () {
    Future<CustomerSession> twoAddresses(FakeBackend backend, {double workLat = -4.30}) async {
      final session = await signedInSession(backend);
      backend.addresses.add(
        CustomerAddress(id: 'address-2', label: 'Work', address: '9 Rue du Port', lat: workLat, lng: 15.28),
      );
      await session.refreshAddresses();
      return session;
    }

    Widget opener() => Scaffold(
          body: Builder(
            builder: (context) => Center(
              child: TextButton(
                key: const Key('open-sheet'),
                onPressed: () => showAddressSheet(context),
                child: const Text('Open'),
              ),
            ),
          ),
        );

    testWidgets('lists saved addresses, current location and a new one; a pick changes the place', (tester) async {
      final session = await twoAddresses(FakeBackend());
      await pump(tester, opener());

      await tester.tap(find.byKey(const Key('open-sheet')));
      await settle(tester, 2);
      expect(find.byKey(const Key('address-sheet-saved-address-1')), findsOneWidget);
      expect(find.byKey(const Key('address-sheet-current-location')), findsOneWidget);
      expect(find.byKey(const Key('address-sheet-new')), findsOneWidget);

      await tester.tap(find.byKey(const Key('address-sheet-saved-address-2')));
      await settle(tester);

      expect(session.deliveryPoint!.addressId, 'address-2');
      expect(find.byKey(const Key('address-changed')), findsOneWidget);
    });

    testWidgets('a bag from a restaurant that does not reach the new place: keep the old one', (tester) async {
      // Work is outside every zone in the fake.
      final session = await twoAddresses(FakeBackend(), workLat: -4.40);
      CartController.instance.setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger');
      CartController.instance.add(const CartItem(id: 'item-wings', menuItemId: 'item-wings', name: 'Wings', price: 4000, image: ''));
      await pump(tester, opener());

      await tester.tap(find.byKey(const Key('open-sheet')));
      await settle(tester, 2);
      await tester.tap(find.byKey(const Key('address-sheet-saved-address-2')));
      await settle(tester);

      expect(find.byKey(const Key('address-bag-conflict')), findsOneWidget);
      await tester.tap(find.byKey(const Key('address-go-back')));
      await settle(tester);

      expect(session.deliveryPoint!.addressId, 'address-1');
      expect(CartController.instance.itemCount, 1);
    });

    testWidgets('... or empty the bag and move', (tester) async {
      final session = await twoAddresses(FakeBackend(), workLat: -4.40);
      CartController.instance.setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger');
      CartController.instance.add(const CartItem(id: 'item-wings', menuItemId: 'item-wings', name: 'Wings', price: 4000, image: ''));
      await pump(tester, opener());

      await tester.tap(find.byKey(const Key('open-sheet')));
      await settle(tester, 2);
      await tester.tap(find.byKey(const Key('address-sheet-saved-address-2')));
      await settle(tester);
      await tester.tap(find.byKey(const Key('address-empty-bag')));
      await settle(tester);

      expect(session.deliveryPoint!.addressId, 'address-2');
      expect(CartController.instance.itemCount, 0);
    });
  });

  group('Offers', () {
    test('best deal first: the biggest saving, then free delivery, then promoted', () {
      final ranked = BrowseController.rankDeals([
        assembled(row('plain', fee: 100000)),
        assembled(row('promoted', fee: 100000, promoted: true)),
        assembled(row('free', fee: 0)),
        assembled(row('ten', fee: 100000, offers: [percentOffer('TEN', 1000)])),
        assembled(row('twenty', fee: 100000, offers: [percentOffer('TWENTY', 2000)])),
      ]);

      expect(ranked.map((r) => r.name), ['twenty', 'ten', 'free', 'promoted']);
    });

    test('shown at once from the list, then from the server\'s own ranking', () async {
      final backend = FakeBackend()
        ..restaurantsOverride = [
          ServiceableRestaurant.fromJson(row('free', fee: 0)),
          ServiceableRestaurant.fromJson(row('plain', fee: 100000)),
        ];
      await guestBrowsingSession(backend);
      final browse = CustomerServices.instance.browse;

      expect(browse.offers.map((r) => r.name), ['free']);

      backend.offerRows = [ServiceableRestaurant.fromJson(row('server', fee: 0))];
      await browse.refreshOffers();

      expect(backend.calls, contains('offers'));
      expect(browse.offers.map((r) => r.name), ['server']);
    });

    testWidgets('the screen lists each deal, and a code opens its sheet', (tester) async {
      installFakeNetworkImages();
      final backend = FakeBackend()
        ..restaurantsOverride = [
          ServiceableRestaurant.fromJson(row('burger-lab', fee: 150000, offers: [percentOffer('NOEL15', 1500)])),
          ServiceableRestaurant.fromJson(row('plain', fee: 100000)),
        ];
      await guestBrowsingSession(backend);
      await pump(tester, const OffersScreen());
      await settle(tester);

      expect(find.byKey(const Key('deal-r-burger-lab')), findsOneWidget);
      expect(find.byKey(const Key('deal-r-plain')), findsNothing);
      expect(find.text('15% off'), findsOneWidget);

      await tester.tap(find.text('15% off'));
      await settle(tester);
      expect(find.byKey(const Key('offer-sheet')), findsOneWidget);
      expect(find.text('NOEL15'), findsOneWidget);
    });

    testWidgets('nothing on: says so instead of a blank page', (tester) async {
      await guestBrowsingSession(FakeBackend()..restaurantsOverride = [ServiceableRestaurant.fromJson(row('plain', fee: 100))]);
      await pump(tester, const OffersScreen());
      await settle(tester);
      expect(find.byKey(const Key('offers-empty')), findsOneWidget);
    });
  });

  group('personal Home', () {
    const wings = UsualDish(
      itemId: 'item-wings',
      name: 'Bone-in Wings',
      branchId: 'branch-burger',
      restaurant: 'Burger Lab',
      timesOrdered: 3,
    );

    test('favourites first, but a closed favourite does not jump the open ones', () {
      final list = [
        assembled(row('a')),
        assembled(row('b')),
        assembled(row('closed', orderable: false)),
        assembled(row('c')),
      ];

      expect(favouritesFirst(list, ['r-c', 'r-closed']).map((r) => r.name), ['c', 'a', 'b', 'closed']);
      expect(favouritesFirst(list, const []).map((r) => r.name), ['a', 'b', 'closed', 'c']);
    });

    test('"Order again": delivered only, newest first, one per restaurant, ten at most', () {
      CustomerOrder order(String id, String status, String branch) => CustomerOrder(
            id: id,
            reference: id,
            status: status,
            isActive: false,
            totalCentimes: 0,
            itemCount: 1,
            branchId: branch,
          );

      final picked = HomeOrderAgain.pick([
        order('1', 'delivered', 'b1'),
        order('2', 'cancelled', 'b2'),
        order('3', 'delivered', 'b1'),
        order('4', 'delivered', 'b3'),
        for (var i = 0; i < 12; i++) order('x$i', 'delivered', 'bx$i'),
      ]);

      expect(picked.first.id, '1');
      expect(picked.map((o) => o.id), isNot(contains('2')));
      expect(picked.map((o) => o.id), isNot(contains('3')));
      expect(picked, hasLength(10));
    });

    test('"Your usual" is read once, kept, and dropped on sign-out', () async {
      final backend = FakeBackend()..usualDishes = [wings];
      final session = await signedInSession(backend);
      final browse = CustomerServices.instance.browse;

      await browse.refreshUsual();
      expect(browse.usual.single.itemId, 'item-wings');

      // Fresh: not asked again.
      await browse.refreshUsual();
      expect(backend.calls.where((c) => c == 'usual'), hasLength(1));

      await session.logout();
      expect(browse.usual, isEmpty);
    });

    testWidgets('"Your usual" puts the same dish back in the bag in one tap', (tester) async {
      installFakeNetworkImages();
      final backend = FakeBackend()..usualDishes = [wings];
      await signedInSession(backend);
      await pump(tester, const ImmersiveHomeScreen());
      await settle(tester);

      expect(find.byKey(const Key('home-your-usual')), findsOneWidget);
      final add = find.byKey(const Key('usual-add-item-wings'));
      await tester.ensureVisible(add);
      await tester.pump();
      await tester.tap(add);
      await settle(tester);

      final line = CartController.instance.items.single;
      expect(line.menuItemId, 'item-wings');
      expect(find.text('Bone-in Wings is in your bag'), findsOneWidget);
    });

    testWidgets('a guest sees no "Your usual" and no "Order again"', (tester) async {
      installFakeNetworkImages();
      await guestBrowsingSession(FakeBackend()..usualDishes = [wings]);
      await pump(tester, const ImmersiveHomeScreen());
      await settle(tester);

      expect(find.byKey(const Key('home-your-usual')), findsNothing);
      expect(find.byKey(const Key('home-order-again')), findsNothing);
    });

    testWidgets('recent searches show on Home once there are some', (tester) async {
      installFakeNetworkImages();
      await guestBrowsingSession(FakeBackend());
      CartController.instance.clearRecentSearches();
      await pump(tester, const ImmersiveHomeScreen());
      await settle(tester);
      expect(find.byKey(const Key('home-recent-searches')), findsNothing);

      CartController.instance.pushRecentSearch('pizza');
      await settle(tester, 1);
      expect(find.byKey(const Key('home-recent-pizza')), findsOneWidget);
      CartController.instance.clearRecentSearches();
    });

    testWidgets('restaurant rows show the delivery fee for this address (plan F3)', (tester) async {
      installFakeNetworkImages();
      await guestBrowsingSession(FakeBackend()
        ..restaurantsOverride = [
          ServiceableRestaurant.fromJson(row('burger-lab', fee: 200000)),
          ServiceableRestaurant.fromJson(row('free', fee: 0)),
        ]);
      await pump(tester, const ImmersiveHomeScreen());
      await settle(tester);

      expect(find.text('Delivery 2 000 FC'), findsWidgets);
      expect(find.text('Free delivery'), findsWidgets);
    });
  });

  group('the restaurant list kept for an instant start (plan F8)', () {
    const gombe = DeliveryPoint(lat: -4.33, lng: 15.31, label: 'Pinned location', line: '');

    MemoryLocalStore keptMemory({required DateTime readAt}) => MemoryLocalStore()
      ..values['tastylife.delivery_point'] = jsonEncode(gombe.toJson())
      ..values['tastylife.restaurant_list'] = jsonEncode({
        'lat': gombe.lat,
        'lng': gombe.lng,
        'read_at': readAt.toUtc().toIso8601String(),
        'restaurants': [row('kept-place')],
      });

    test('shown at once on launch, then replaced by the fresh list', () async {
      final backend = FakeBackend();
      final hold = Completer<void>();
      backend.holdNextRestaurants = hold;
      final session = installFakeBackend(backend, memory: keptMemory(readAt: DateTime.now()));

      await session.bootstrap();

      expect(session.discoveryStatus, DiscoveryStatus.loaded);
      expect(session.restaurants.single.name, 'kept-place');
      expect(session.isRefreshingKeptList, isTrue);

      hold.complete();
      await pumpEventQueue();

      expect(session.restaurants, hasLength(4));
      expect(session.isRefreshingKeptList, isFalse);
    });

    test('too old to trust: grey placeholders instead', () async {
      final backend = FakeBackend();
      final hold = Completer<void>();
      backend.holdNextRestaurants = hold;
      final session = installFakeBackend(
        backend,
        memory: keptMemory(readAt: DateTime.now().subtract(const Duration(hours: 5))),
      );

      await session.bootstrap();

      expect(session.discoveryStatus, DiscoveryStatus.loading);
      expect(session.restaurants, isEmpty);
      hold.complete();
      await pumpEventQueue();
    });

    test('no answer: the kept list stays rather than an error', () async {
      final backend = FakeBackend()
        ..nextFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      final session = installFakeBackend(backend, memory: keptMemory(readAt: DateTime.now()));

      await session.bootstrap();
      await pumpEventQueue();

      expect(session.discoveryStatus, DiscoveryStatus.loaded);
      expect(session.restaurants.single.name, 'kept-place');
    });

    test('going back to a place shows its list at once; never another place\'s', () async {
      final backend = FakeBackend();
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');
      await session.useTemporaryPoint(lat: -4.32, lng: 15.31, label: 'Elsewhere');

      final hold = Completer<void>();
      backend.holdNextRestaurants = hold;
      final back = session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');

      expect(session.discoveryStatus, DiscoveryStatus.loaded);
      expect(session.restaurants, hasLength(4));
      hold.complete();
      await back;

      // A place never read before still starts empty.
      final pending = session.useTemporaryPoint(lat: -4.31, lng: 15.29, label: 'New');
      expect(session.discoveryStatus, DiscoveryStatus.loading);
      expect(session.restaurants, isEmpty);
      await pending;
    });

    test('the list read is written down for the next launch, and goes with a forgotten place', () async {
      final memory = MemoryLocalStore();
      final backend = FakeBackend()
        ..token = 'token-abc'
        ..restaurantsOverride = [ServiceableRestaurant.fromJson(row('burger-lab'))];
      backend.addresses.add(FakeBackend.home);
      final session = installFakeBackend(backend, memory: memory);
      await session.bootstrap();
      await pumpEventQueue();

      expect(memory.values['tastylife.restaurant_list'], contains('burger-lab'));

      await session.logout();
      await pumpEventQueue();
      expect(memory.values.containsKey('tastylife.restaurant_list'), isFalse);
    });
  });
}
