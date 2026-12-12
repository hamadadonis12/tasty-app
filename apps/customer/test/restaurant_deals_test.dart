import 'package:customer/domain/models/browse_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/screens/customer/offers_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/restaurant_facts.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// A deal as GET /customer/deals and a branch's menu send it.
Map<String, dynamic> dealJson({
  String id = 'deal-1',
  String kind = 'percent',
  String branch = 'branch-burger',
  int percentBps = 2000,
  int amountMinor = 0,
  int? buy,
  int? get,
  String headline = '20% off the whole menu',
}) =>
    {
      'id': id,
      'kind': kind,
      'restaurant': {'id': 'r-burger', 'name': 'Burger Lab'},
      'branch': {'id': branch, 'name': 'Gombe'},
      'ends_at': null,
      'percent_bps': percentBps,
      'amount_minor': amountMinor,
      'currency': 'CDF',
      'buy_quantity': buy,
      'get_quantity': get,
      'headline': headline,
      'conditions': ['On orders of 10 000 FC or more'],
    };

RestaurantDeal deal({String id = 'deal-1', String kind = 'percent', String branch = 'branch-burger', int percentBps = 2000}) =>
    RestaurantDeal.fromJson(dealJson(id: id, kind: kind, branch: branch, percentBps: percentBps,
        headline: kind == 'free_delivery' ? 'Free delivery' : '20% off the whole menu'))!;

/// Offers restaurants run themselves (restaurant portal "Offers") reach the
/// customer app (close-out): on the Offers screen and the restaurant page as
/// badges ("20% off", "Free delivery"), beside the advertised codes.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() => CartController.instance.clear());
  tearDown(() {
    CartController.instance.clear();
    teardownFakeBackend();
  });

  group('reading a deal', () {
    test('from the server, with the numbers for its badge', () {
      final d = RestaurantDeal.fromJson(dealJson())!;
      expect(d.branchId, 'branch-burger');
      expect(d.restaurantId, 'r-burger');
      expect(d.percentBps, 2000);
      expect(d.conditions, ['On orders of 10 000 FC or more']);
      expect(d.savingBps, 2000);
    });

    test('one without an id or a branch is skipped', () {
      final list = RestaurantDeal.listFrom([
        dealJson(),
        {'id': '', 'branch': {'id': 'b'}},
        {'id': 'x'},
        'not a deal',
      ]);
      expect(list.map((d) => d.id), ['deal-1']);
      expect(RestaurantDeal.listFrom(null), isEmpty);
    });

    test('a branch menu carries its deals', () {
      final menu = BranchMenu.fromJson({
        'restaurant': {'id': 'r-burger', 'name': 'Burger Lab'},
        'branch': {'id': 'branch-burger', 'name': 'Gombe'},
        'categories': [],
        'offers': [dealJson()],
      });
      expect(menu.deals.single.id, 'deal-1');
    });

    test('badges say it in a few words', () {
      expect(dealLabel(RestaurantDeal.fromJson(dealJson())!), '20% off');
      expect(dealLabel(RestaurantDeal.fromJson(dealJson(percentBps: 1250))!), '12.5% off');
      expect(dealLabel(RestaurantDeal.fromJson(dealJson(kind: 'free_delivery', percentBps: 0))!), 'Free delivery');
      expect(dealLabel(RestaurantDeal.fromJson(dealJson(kind: 'buy_x_get_y', buy: 2, get: 1))!), 'Buy 2, get 1 free');
      expect(dealLabel(RestaurantDeal.fromJson(dealJson(kind: 'fixed', amountMinor: 500000))!), contains('off'));
      // A kind this version does not know: the server's own words.
      expect(dealLabel(RestaurantDeal.fromJson(dealJson(kind: 'mystery', headline: 'A surprise'))!), 'A surprise');
    });
  });

  group('the restaurant list and Offers', () {
    test('restaurants that deliver here carry their own deals; others are not asked about', () async {
      final backend = FakeBackend()
        ..deals = [
          deal(),
          deal(id: 'deal-far', branch: 'branch-nowhere'),
        ];
      await guestBrowsingSession(backend);
      final catalogue = CustomerServices.instance.catalogue;
      await catalogue.refreshDeals();

      expect(catalogue.byBranchId('branch-burger')!.deals.map((d) => d.id), ['deal-1']);
      expect(catalogue.byBranchId('branch-burger')!.hasDeal, isTrue);
      expect(catalogue.dealsFor('branch-nowhere'), isEmpty);
    });

    test('a restaurant whose only deal is its own is on the Offers list, best first', () async {
      final backend = FakeBackend()
        ..deals = [
          deal(id: 'deal-free', kind: 'free_delivery', branch: 'branch-shawar', percentBps: 0),
          deal(),
        ];
      await guestBrowsingSession(backend);
      await CustomerServices.instance.catalogue.refreshDeals();
      final browse = CustomerServices.instance.browse;

      // From the list on screen, and after the server's own list, which knows
      // only codes, free delivery and promotions.
      final before = browse.offers.map((r) => r.branchId).toList();
      expect(before.indexOf('branch-burger'), lessThan(before.indexOf('branch-shawar')));

      backend.offerRows = const [];
      await browse.refreshOffers();
      final after = browse.offers.map((r) => r.branchId).toList();
      expect(after, containsAllInOrder(['branch-burger', 'branch-shawar']));
    });

    testWidgets('the Offers screen shows the badge; a tap explains it, without a code', (tester) async {
      installFakeNetworkImages();
      final backend = FakeBackend()..deals = [deal()];
      await guestBrowsingSession(backend);
      await tester.runAsync(() => CustomerServices.instance.catalogue.refreshDeals());

      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const OffersScreen()));
      for (var i = 0; i < 4; i++) {
        await tester.pump(const Duration(milliseconds: 300));
      }

      expect(find.byKey(const Key('deal-r-burger-deal-1')), findsOneWidget);
      await tester.tap(find.byKey(const Key('deal-r-burger-deal-1')));
      for (var i = 0; i < 4; i++) {
        await tester.pump(const Duration(milliseconds: 300));
      }
      expect(find.byKey(const Key('deal-sheet')), findsOneWidget);
      expect(find.text('20% off the whole menu'), findsOneWidget);
      expect(find.text('No code needed: it is taken off at checkout.'), findsOneWidget);
    });

    testWidgets('the restaurant page shows the badge next to the codes', (tester) async {
      installFakeNetworkImages();
      final backend = FakeBackend()..deals = [deal()];
      await guestBrowsingSession(backend);
      await tester.runAsync(() => CustomerServices.instance.catalogue.refreshDeals());
      final restaurant = CustomerServices.instance.catalogue.byBranchId('branch-burger')!;

      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(theme: TastyTheme.lightTheme, home: RestaurantDetailScreen(restaurant: restaurant)),
      );
      for (var i = 0; i < 4; i++) {
        await tester.pump(const Duration(milliseconds: 300));
      }

      // Still there once the menu, which carries its own list, has loaded.
      expect(find.byKey(const Key('restaurant-deal-deal-1')), findsOneWidget);
      expect(find.text('20% off'), findsWidgets);
    });
  });
}
