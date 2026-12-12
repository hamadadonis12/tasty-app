import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/branch_status.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/catalogue/branch_state_label.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/features/orders/order_words.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/tracking/customer_map.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The customer app audit's launch fixes (P0): one clear state per
/// restaurant, sold-out and not-served-now dishes, unpaid and cancelled
/// orders in plain words, and no developer wording.
void main() {
  // 10:00 on a Thursday, on this phone.
  final now = DateTime(2026, 12, 3, 10);

  Restaurant storefront({BranchStatus? status, List<MenuItem> menu = const []}) => Restaurant(
        id: 'r-burger',
        name: 'Burger Lab',
        cuisine: 'Burgers',
        district: 'Gombe',
        heroImage: '',
        rating: 0,
        reviewCount: 0,
        etaMinutes: 25,
        deliveryFee: 0,
        priceLevel: '',
        menu: menu,
        assetKey: 'burger-lab',
        branchStatus: status,
      );

  group('one state per branch (P0-1)', () {
    test('the API state is read as it is sent', () {
      final busy = BranchStatus.fromApi({'code': 'busy', 'opens_at': null, 'extra_minutes': 20});
      expect(busy.state, BranchState.busy);
      expect(busy.extraMinutes, 20);
      expect(busy.canOrder, isTrue);

      final paused = BranchStatus.fromApi({'code': 'paused', 'opens_at': '2026-12-03T10:45:00Z', 'extra_minutes': null});
      expect(paused.state, BranchState.paused);
      expect(paused.opensAt, DateTime.utc(2026, 12, 3, 10, 45));
      expect(paused.canOrder, isFalse);

      expect(BranchStatus.fromApi({'code': 'closed_today'}).state, BranchState.closedToday);
      expect(BranchStatus.fromApi({'code': 'unavailable'}).state, BranchState.unavailable);
    });

    test('an API without a state is read from its yes/no fields', () {
      expect(BranchStatus.fromApi(null, isOpen: true, orderable: true).state, BranchState.open);
      expect(BranchStatus.fromApi(null, isOpen: true, orderable: true, busy: true, busyMinutes: 15).state, BranchState.busy);
      expect(
        BranchStatus.fromApi(null, isOpen: false, nextOpeningAt: DateTime(2026, 12, 3, 18).toIso8601String(), now: now).state,
        BranchState.closed,
      );
      expect(
        BranchStatus.fromApi(null, isOpen: false, nextOpeningAt: DateTime(2026, 12, 4, 11).toIso8601String(), now: now).state,
        BranchState.closedToday,
      );
    });

    test('busy never reads as closed, and every state has its words', () {
      String? short(BranchStatus s) => BranchStateText.short(s, now: now);

      expect(short(BranchStatus.open), isNull);
      expect(short(const BranchStatus(BranchState.busy, extraMinutes: 20)), 'Busy · +20 min');
      expect(short(const BranchStatus(BranchState.busy, extraMinutes: 20)), isNot(contains('Closed')));
      expect(short(BranchStatus(BranchState.paused, opensAt: DateTime(2026, 12, 3, 10, 45))), 'Paused · back at 10:45');
      // Paused for the rest of the day (restaurant ops): back tomorrow, said so.
      expect(short(BranchStatus(BranchState.paused, opensAt: DateTime(2026, 12, 4, 9))), 'Paused · back tomorrow at 09:00');
      expect(
        BranchStateText.sentence(BranchStatus(BranchState.paused, opensAt: DateTime(2026, 12, 4, 9)), now: now),
        'Not taking orders right now. Back tomorrow at 09:00.',
      );
      expect(short(BranchStatus(BranchState.closed, opensAt: DateTime(2026, 12, 3, 18))), 'Closed now · opens at 18:00');
      expect(
        short(BranchStatus(BranchState.closedToday, opensAt: DateTime(2026, 12, 4, 11))),
        'Closed today · opens tomorrow at 11:00',
      );
      expect(short(const BranchStatus(BranchState.closedToday)), 'Closed today');
      expect(short(BranchStatus.outOfZone), 'Not delivering to your address');

      expect(
        BranchStateText.sentence(const BranchStatus(BranchState.busy, extraMinutes: 20), now: now),
        'Busy right now: orders take about 20 min longer. You can still order.',
      );
    });

    test('the listing and the menu carry it; the menu, read later, wins', () {
      final listed = ServiceableRestaurant.fromJson({
        'id': 'r-burger',
        'branch_id': 'branch-burger',
        'is_open': true,
        'orderable': true,
        'state': {'code': 'open', 'opens_at': null, 'extra_minutes': null},
      });
      final menu = BranchMenu.fromJson({
        'restaurant': {'id': 'r-burger', 'name': 'Burger Lab'},
        'branch': {
          'id': 'branch-burger',
          'busy': true,
          'state': {'code': 'busy', 'opens_at': null, 'extra_minutes': 20},
        },
        'categories': [],
      });

      expect(listed.status.state, BranchState.open);
      final assembled = CatalogueAssembler.restaurant(listed, menu: menu);
      expect(assembled.status.state, BranchState.busy);
      expect(assembled.canOrder, isTrue);
    });

    testWidgets('the restaurant page says it, and a busy kitchen can still be ordered from', (tester) async {
      installFakeBackend(FakeBackend());
      addTearDown(teardownFakeBackend);
      await tester.binding.setSurfaceSize(const Size(390, 1600));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      const dish = MenuItem(id: 'dish-1', name: 'Lab Classic', description: '', price: 8500, image: '');
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(MaterialApp(
          theme: TastyTheme.lightTheme,
          home: RestaurantDetailScreen(
            restaurant: storefront(status: const BranchStatus(BranchState.busy, extraMinutes: 20), menu: const [dish]),
          ),
        ));
        await tester.pump();
      });

      expect(find.byKey(const Key('branch-state-banner')), findsOneWidget);
      expect(find.textContaining('Busy right now'), findsOneWidget);
      expect(find.textContaining('Closed'), findsNothing);

      await tester.pumpWidget(const SizedBox());
    });

    testWidgets('the dish page uses the same words: busy adds, closed says when it opens', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      const dish = MenuItem(id: 'dish-1', name: 'Lab Classic', description: '', price: 8500, image: '');

      await withFakeNetworkImages(() async {
        await tester.pumpWidget(MaterialApp(
          home: CustomizeOrderScreen(
            item: dish,
            restaurant: storefront(status: const BranchStatus(BranchState.busy, extraMinutes: 20)),
          ),
        ));
        await tester.pump();
      });
      expect(find.textContaining('Add to bag'), findsOneWidget);
      expect(find.textContaining('Closed now'), findsNothing);

      final opensAt = DateTime.now().add(const Duration(hours: 1));
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(MaterialApp(
          home: CustomizeOrderScreen(
            key: const Key('closed'),
            item: dish,
            restaurant: storefront(status: BranchStatus(BranchState.closed, opensAt: opensAt)),
          ),
        ));
        await tester.pump();
      });
      expect(find.text('Closed now · opens at ${BranchStateText.hhmm(opensAt)}'), findsOneWidget);
      expect(find.textContaining('Add to bag'), findsNothing);
    });
  });

  group('fresh data (P0-2)', () {
    late FakeBackend backend;

    setUp(() => backend = FakeBackend());
    tearDown(teardownFakeBackend);

    test('a menu is read again once it is a few minutes old', () async {
      final session = await guestBrowsingSession(backend);
      final catalogue = CustomerServices.instance.catalogue;
      var clock = DateTime(2026, 12, 3, 10);
      catalogue.clock = () => clock;

      await catalogue.loadMenu('branch-burger');
      await catalogue.loadMenu('branch-burger');
      expect(backend.calls.where((c) => c == 'menu'), hasLength(1), reason: 'fresh: kept');

      clock = clock.add(const Duration(minutes: 4));
      expect(catalogue.isMenuFresh('branch-burger'), isFalse);
      await catalogue.loadMenu('branch-burger');
      expect(backend.calls.where((c) => c == 'menu'), hasLength(2));
      expect(session.deliveryPoint, isNotNull);
    });

    test('refreshing on return keeps the list on screen, even when the read fails', () async {
      final session = await guestBrowsingSession(backend);
      final catalogue = CustomerServices.instance.catalogue;
      await catalogue.loadMenu('branch-burger');
      final before = session.restaurants.length;
      expect(before, greaterThan(0));

      backend.nextFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      final refreshing = catalogue.refreshAll();
      // Never emptied while it is asked.
      expect(session.restaurants, hasLength(before));
      await refreshing;

      expect(session.restaurants, hasLength(before));
      expect(session.discoveryStatus, DiscoveryStatus.loaded);
      expect(backend.calls.where((c) => c == 'restaurants').length, greaterThanOrEqualTo(2));
      expect(backend.calls.where((c) => c == 'menu'), hasLength(2), reason: 'the open menu is read again');
    });
  });

  group('sold out and not served now (P0-3)', () {
    test('a dish outside its hours is not sold out, and says when it is served', () {
      final later = MenuItemDto.fromJson({
        'id': 'eggs',
        'name': 'Eggs',
        'price_centimes': 300000,
        'available': false,
        'availability': 'available',
        'available_from': DateTime(2026, 12, 4, 7).toUtc().toIso8601String(),
      });
      final gone = MenuItemDto.fromJson({
        'id': 'fries',
        'name': 'Fries',
        'price_centimes': 300000,
        'available': false,
        'availability': 'out_of_stock_until_open',
      });

      expect(later.soldOut, isFalse);
      expect(gone.soldOut, isTrue);

      final item = CatalogueAssembler.menuItem(later, 'Breakfast', 'burger-lab');
      expect(item.soldOut, isFalse);
      expect(item.availableFrom, isNotNull);
      expect(
        CatalogueAssembler.availableFromNote(DateTime(2026, 12, 4, 7), now: now),
        'Available tomorrow from 07:00',
      );
      expect(CatalogueAssembler.availableFromNote(DateTime(2026, 12, 3, 18), now: now), 'Available from 18:00');
      expect(CatalogueAssembler.menuItem(gone, 'Sides', 'burger-lab').soldOut, isTrue);
    });

    testWidgets('on the menu a sold-out dish is greyed with "Sold out" and no add button', (tester) async {
      installFakeBackend(FakeBackend());
      addTearDown(teardownFakeBackend);
      await tester.binding.setSurfaceSize(const Size(390, 1600));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      const menu = [
        MenuItem(id: 'ok', name: 'Lab Classic', description: '', price: 8500, image: ''),
        MenuItem(id: 'gone', name: 'Fries', description: '', price: 3000, image: '', available: false),
      ];
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(MaterialApp(
          theme: TastyTheme.lightTheme,
          home: RestaurantDetailScreen(restaurant: storefront(menu: menu)),
        ));
        await tester.pump();
      });

      expect(find.byKey(const Key('menu-item-unavailable-gone')), findsOneWidget);
      expect(find.byKey(const Key('menu-item-state-gone')), findsOneWidget);
      expect(find.text('Sold out'), findsOneWidget);
      expect(find.byKey(const Key('menu-item-unavailable-ok')), findsNothing);
      expect(find.byKey(const Key('menu-item-state-ok')), findsNothing);

      await tester.pumpWidget(const SizedBox());
    });

    testWidgets('the dish page of a sold-out dish cannot add it', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(const MaterialApp(
          home: CustomizeOrderScreen(
            item: MenuItem(id: 'gone', name: 'Fries', description: '', price: 3000, image: '', available: false),
          ),
        ));
        await tester.pump();
      });

      expect(find.text('Sold out'), findsOneWidget);
      expect(CartController.instance.items, isEmpty);
    });
  });

  group('unpaid and cancelled orders (P0-6, P0-7)', () {
    CustomerOrder order(Map<String, dynamic> extra) => CustomerOrder.fromJson({
          'id': 'order-1',
          'reference': 'TL-0001',
          'status': 'placed',
          'is_active': true,
          'total_centimes': 1000000,
          'amount_due_centimes': 1000000,
          'item_count': 1,
          ...extra,
        });

    test('an unpaid mobile-money order says it waits for payment, not that the restaurant has it', () {
      final unpaid = order({'payment_method': 'mpesa', 'awaiting_payment': true});

      expect(unpaid.canPayNow, isTrue);
      expect(TrackingController.orderStatusLabel(unpaid, null), 'Waiting for payment');

      final paid = order({'payment_method': 'mpesa', 'awaiting_payment': false, 'paid_at': '2026-12-03T09:00:00Z'});
      expect(paid.canPayNow, isFalse);
      expect(TrackingController.orderStatusLabel(paid, null), 'Sent to the restaurant');
    });

    test('a cancellation is explained from its code, with what happens to the money', () {
      final noDriver = order({
        'status': 'cancelled',
        'cancellation_code': 'no_driver',
        'payment_method': 'mpesa',
        'paid_at': '2026-12-03T09:00:00Z',
      });
      expect(OrderWords.cancellationReason(noDriver), 'No driver was available to deliver your order.');
      expect(OrderWords.moneyAfterCancel(noDriver), 'Your payment of 10 000 FC will be refunded to your M-Pesa account.');

      final unpaid = order({'status': 'cancelled', 'cancellation_code': 'payment_not_received', 'payment_method': 'airtel_money'});
      expect(OrderWords.cancellationReason(unpaid), contains('payment did not arrive in time'));
      expect(OrderWords.moneyAfterCancel(unpaid), 'Nothing was charged.');

      final cash = order({'status': 'cancelled', 'cancellation_code': 'too_busy', 'payment_method': 'cash'});
      expect(OrderWords.moneyAfterCancel(cash), startsWith('Nothing was charged'));

      // A code this version does not know: the server's own sentence.
      final unknown = order({'status': 'cancelled', 'cancellation_code': 'new_reason', 'cancellation_reason': 'Server words.'});
      expect(OrderWords.cancellationReason(unknown), 'Server words.');

      expect(OrderWords.cancellationReason(order({})), isNull);
    });
  });

  group('no developer words (P0-8)', () {
    testWidgets('a map with no key shows the addresses, small, and nothing technical', (tester) async {
      installFakeBackend(FakeBackend());
      addTearDown(teardownFakeBackend);

      await tester.pumpWidget(const MaterialApp(
        home: Scaffold(
          body: CustomerMap(
            configuredOverride: false,
            markers: [
              MapMarker(id: 'pickup', lat: -4.31, lng: 15.30, label: 'Burger Lab', kind: MapMarkerKind.pickup),
              MapMarker(id: 'dropoff', lat: -4.32, lng: 15.31, label: '12 Avenue du Commerce', kind: MapMarkerKind.dropoff),
              MapMarker(id: 'driver', lat: -4.315, lng: 15.305, label: 'Jean', kind: MapMarkerKind.driver),
            ],
          ),
        ),
      ));

      expect(find.text('Burger Lab'), findsOneWidget);
      expect(find.text('12 Avenue du Commerce'), findsOneWidget);
      expect(find.textContaining('build'), findsNothing);
      expect(find.textContaining('Maps key'), findsNothing);
      expect(tester.getSize(find.byKey(const Key('map-unavailable'))).height, lessThan(240));
    });
  });
}
