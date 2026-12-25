import 'package:customer/domain/models/browse_models.dart';
import 'package:customer/domain/models/offer_zone_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/domain/models/plus_models.dart';
import 'package:customer/features/plus/plus_screen.dart';
import 'package:customer/features/rewards/rewards_screen.dart';
import 'package:customer/l10n/points_format.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/screens/customer/find_my_craving_screen.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/screens/customer/offer_zone_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart' show GlassTabBar;

import '_fake_network_images.dart';
import 'support/fake_backend.dart';
import 'support/fake_plus.dart';

/// The TastyLife Plus package in the app: the Points tab labelled with the
/// balance, guests kept out of the Offer zone and Points, the Offer zone's
/// filters, the Plus page ("Coming soon" until paying is open, a member's
/// status and cancel), Profile as the one settings page, and Plus at
/// checkout.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Finder tabLabel(String label) => find.descendant(of: find.byType(GlassTabBar), matching: find.text(label));

  Future<void> pumpShell(WidgetTester tester, {int tab = 0}) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: HomeShell(initialIndex: tab)));
    await tester.pump(const Duration(milliseconds: 400));
  }

  Future<void> pump(WidgetTester tester, Widget screen, {Size size = const Size(390, 1400)}) async {
    await tester.binding.setSurfaceSize(size);
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: screen));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));
  }

  group('points as the app writes them', () {
    tearDown(() => AppLocale.override = 'en');

    test('one point, many, and a long number shortened', () {
      expect(formatPoints(1), '1 pt');
      expect(formatPoints(250), '250 pts');
      expect(formatPoints(10000), '10,000 pts');
      expect(formatPoints(9999, compact: true), '9,999 pts');
      expect(formatPoints(10000, compact: true), '10k pts');
      expect(formatPoints(12500, compact: true), '12.5k pts');
      expect(formatPoints(1250000, compact: true), '1.2M pts');
    });

    test('in French, with French spaces and commas', () {
      AppLocale.override = 'fr';
      expect(formatPoints(10000), '10 000 pts');
      expect(formatPoints(12500, compact: true), '12,5 k pts');
      expect(formatPoints(1), '1 pt');
    });
  });

  group('the bottom bar', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    testWidgets('is Home, Offer zone, Orders, Points, Profile, and Points shows the balance', (tester) async {
      final backend = FakeBackend()..loyaltyPoints = 12500;
      final session = await signedInSession(backend);
      await session.refreshLoyalty();
      await pumpShell(tester);

      final order = ['Home', 'Offer zone', 'Orders', '12.5k pts', 'Profile'];
      for (final label in order) {
        expect(tabLabel(label), findsWidgets, reason: label);
      }
      final xs = [for (final label in order) tester.getCenter(tabLabel(label).first).dx];
      for (var i = 1; i < xs.length; i++) {
        expect(xs[i], greaterThan(xs[i - 1]), reason: '${order[i]} after ${order[i - 1]}');
      }
      expect(tabLabel('Discover'), findsNothing);
    });

    testWidgets('a single point reads "1 pt"', (tester) async {
      final backend = FakeBackend()..loyaltyPoints = 1;
      final session = await signedInSession(backend);
      await session.refreshLoyalty();
      await pumpShell(tester);

      expect(tabLabel('1 pt'), findsWidgets);
    });

    testWidgets('a guest sees "Points" with no number, and sign-in prompts on Offer zone and Points', (tester) async {
      final session = installFakeBackend(FakeBackend());
      await session.bootstrap();
      await pumpShell(tester);

      expect(tabLabel('Points'), findsWidgets);
      expect(find.descendant(of: find.byType(GlassTabBar), matching: find.textContaining(RegExp(r'^\d.* pts?$'))), findsNothing);

      await tester.tap(tabLabel('Offer zone').first);
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byKey(const Key('offer-zone-guest')), findsOneWidget);
      expect(find.byKey(const Key('offer-zone-list')), findsNothing);

      await tester.tap(tabLabel('Points').first);
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byKey(const Key('rewards-guest')), findsOneWidget);
      expect(find.byKey(const Key('rewards-points')), findsNothing);
    });
  });

  group('the craving search', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    testWidgets('is not on Home (UI audit) and opens from search', (tester) async {
      await guestBrowsingSession(FakeBackend());
      await pumpShell(tester);

      // Home's search bar is search only: no craving button beside it.
      expect(find.byKey(const Key('home-ask-craving')), findsNothing);
      expect(find.text('Ask for a craving'), findsNothing);

      await tester.tap(find.byKey(const Key('home-search')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('search-find-my-craving')));
      await tester.pumpAndSettle();
      expect(find.byType(FindMyCravingScreen), findsOneWidget);
    });
  });

  group('Offer zone', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    Restaurant restaurant({bool free = false, List<String> kinds = const []}) => Restaurant(
          id: 'r-${kinds.join()}$free',
          name: 'Test',
          cuisine: '',
          district: 'Gombe',
          heroImage: '',
          rating: 4,
          reviewCount: 10,
          etaMinutes: 20,
          deliveryFee: 2,
          priceLevel: r'$',
          menu: const [],
          freeDelivery: free,
          deals: [
            for (final k in kinds) RestaurantDeal(id: 'd-$k', kind: k, branchId: 'b1', headline: k, percentBps: k == 'percent' ? 2000 : 0),
          ],
        );

    test('each chip keeps its own kind of offer', () {
      final free = restaurant(free: true);
      final percent = restaurant(kinds: ['percent']);
      final bogo = restaurant(kinds: ['buy_x_get_y']);

      expect([free, percent, bogo].where((r) => OfferZoneRules.restaurant(r, OfferZoneFilter.freeDelivery)), [free]);
      expect([free, percent, bogo].where((r) => OfferZoneRules.restaurant(r, OfferZoneFilter.percentOff)), [percent]);
      expect([free, percent, bogo].where((r) => OfferZoneRules.restaurant(r, OfferZoneFilter.mealDeals)), [bogo]);
      expect([free, percent, bogo].where((r) => OfferZoneRules.restaurant(r, OfferZoneFilter.all)), hasLength(3));

      const tenOff = MyDiscountCode(code: 'TEN', label: '10% off');
      const fiveK = MyDiscountCode(code: 'FIVE', label: '5 000 FC off');
      expect(OfferZoneRules.voucher(tenOff, OfferZoneFilter.percentOff), isTrue);
      expect(OfferZoneRules.voucher(fiveK, OfferZoneFilter.percentOff), isFalse);
      expect(OfferZoneRules.voucher(fiveK, OfferZoneFilter.mealDeals), isFalse);
      expect(OfferZoneRules.mealDeals(OfferZoneFilter.freeDelivery), isFalse);
    });

    testWidgets('shows vouchers and meal deals, and the chips narrow them down', (tester) async {
      final backend = FakeBackend()
        ..myCodes = const [
          MyDiscountCode(code: 'TEN', label: '10% off'),
          MyDiscountCode(code: 'FIVE', label: '5 000 FC off'),
        ];
      await signedInSession(backend);
      final plus = FakePlusRepository(mealDealRows: const [
        MealDeal(id: 'm1', name: 'Burger meal', branchId: 'branch-burger', restaurantName: 'Burger Lab', priceCentimes: 900000, separatePriceCentimes: 1150000, savingCentimes: 250000),
      ]);
      installFakePlus(plus);
      await pump(tester, const OfferZoneScreen());
      await tester.pump(const Duration(milliseconds: 300));

      // The chips scroll sideways: "Meal deals" starts past the edge of a
      // 390 dp phone, so scroll to each chip as a person would.
      Future<void> tapChip(String name, double delta) async {
        final chip = find.byKey(Key('offer-filter-$name'));
        final row = find.descendant(of: find.byKey(const Key('offer-zone-list')), matching: find.byType(Scrollable)).at(1);
        await tester.scrollUntilVisible(chip, delta, scrollable: row);
        await tester.pump();
        await tester.tap(chip);
        await tester.pump();
      }

      expect(find.byKey(const Key('offer-voucher-TEN')), findsOneWidget);
      expect(find.byKey(const Key('offer-voucher-FIVE')), findsOneWidget);
      if (plus.calls.contains('mealDeals')) {
        expect(find.byKey(const Key('offer-meal-m1')), findsOneWidget);
        expect(find.text('Save 2 500 FC'), findsOneWidget);
      }

      await tapChip('percent-off', 120);
      expect(find.byKey(const Key('offer-voucher-TEN')), findsOneWidget);
      expect(find.byKey(const Key('offer-voucher-FIVE')), findsNothing);
      expect(find.byKey(const Key('offer-meal-m1')), findsNothing);

      await tapChip('meal-deals', 120);
      expect(find.byKey(const Key('offer-voucher-TEN')), findsNothing);

      await tapChip('free-delivery', -120);
      expect(find.byKey(const Key('offer-voucher-TEN')), findsNothing);
      expect(find.byKey(const Key('offer-meal-m1')), findsNothing);
    });

    testWidgets('says so in French', (tester) async {
      AppLocale.override = 'fr';
      addTearDown(() => AppLocale.override = 'en');
      await signedInSession(FakeBackend());
      await pump(tester, const OfferZoneScreen());

      expect(find.text('Zone promos'), findsOneWidget);
      expect(find.text('Tout'), findsOneWidget);
    });
  });

  group('TastyLife Plus page', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    const plan = PlusPlanInfo(id: 'p1', name: 'Plus monthly', priceMinor: 1500000, periodDays: 30, freeDelivery: true, pointsMultiplierPercent: 200);

    testWidgets('says "Coming soon" instead of a pay button while paying is not open', (tester) async {
      await signedInSession(FakeBackend());
      final plus = FakePlusRepository(answer: const PlusOverview(plans: [plan]));
      installFakePlus(plus);
      await pump(tester, const PlusScreen());

      expect(find.text('Plus monthly'), findsOneWidget);
      expect(find.text('15 000 FC for a month'), findsOneWidget);
      expect(find.text('Free delivery on your orders'), findsOneWidget);
      expect(find.text('2× the points on every order'), findsOneWidget);
      expect(find.byKey(const Key('plus-coming-soon')), findsOneWidget);
      expect(tester.widget<OutlinedButton>(find.byKey(const Key('plus-coming-soon'))).onPressed, isNull);
      expect(find.byKey(const Key('plus-join-p1')), findsNothing);
    });

    testWidgets('offers to join once paying is open', (tester) async {
      await signedInSession(FakeBackend());
      installFakePlus(FakePlusRepository(answer: const PlusOverview(plans: [plan], paymentsAvailable: true, methods: ['mpesa'])));
      await pump(tester, const PlusScreen());

      expect(find.byKey(const Key('plus-join-p1')), findsOneWidget);
      expect(find.byKey(const Key('plus-coming-soon')), findsNothing);
    });

    testWidgets('a new customer can start the free trial once it is switched on', (tester) async {
      await signedInSession(FakeBackend());
      final plus = FakePlusRepository(answer: const PlusOverview(plans: [plan], trialDays: 14));
      installFakePlus(plus);
      await pump(tester, const PlusScreen());

      expect(find.text('Try Plus free for 14 days'), findsOneWidget);
      await tester.tap(find.byKey(const Key('plus-trial')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));

      expect(plus.calls, contains('trial:p1'));
      expect(find.byKey(const Key('plus-trial')), findsNothing);
    });

    testWidgets('a member sees the end date, and cancelling keeps Plus to that date', (tester) async {
      await signedInSession(FakeBackend());
      final plus = FakePlusRepository(
        answer: PlusOverview(
          plans: const [plan],
          subscription: PlusSubscriptionInfo(id: 's1', status: 'active', source: 'paid', planName: 'Plus monthly', endsAt: DateTime(2027, 1, 2), renews: true),
        ),
      );
      installFakePlus(plus);
      await pump(tester, const PlusScreen());

      expect(find.byKey(const Key('plus-status')), findsOneWidget);
      expect(find.text('Renews on 02/01/2027'), findsOneWidget);
      expect(find.byKey(const Key('plus-badge')), findsOneWidget);
      // A member is not offered to join again.
      expect(find.byKey(const Key('plus-coming-soon')), findsNothing);

      await tester.tap(find.byKey(const Key('plus-cancel')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('plus-cancel-confirm')));
      await tester.pumpAndSettle();

      expect(plus.calls, contains('cancel'));
      expect(find.text('Cancelled. Plus runs until 02/01/2027.'), findsWidgets);
      expect(find.byKey(const Key('plus-cancel')), findsNothing);
    });

    testWidgets('a guest is invited to sign in, with no prices', (tester) async {
      final session = installFakeBackend(FakeBackend());
      await session.bootstrap();
      installFakePlus(FakePlusRepository(answer: const PlusOverview(plans: [plan])));
      await pump(tester, const PlusScreen());

      expect(find.byKey(const Key('plus-guest')), findsOneWidget);
      expect(find.text('15 000 FC for a month'), findsNothing);
    });
  });

  group('the Points page', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    testWidgets('shows the Plus card and the balance', (tester) async {
      final backend = FakeBackend()..loyaltyPoints = 1200;
      await signedInSession(backend);
      installFakePlus(FakePlusRepository(answer: const PlusOverview(plans: [
        PlusPlanInfo(id: 'p1', name: 'Plus', priceMinor: 1500000, periodDays: 30, freeDelivery: true),
      ])));
      await pump(tester, const CustomerRewardsScreen());

      expect(find.text('1,200'), findsOneWidget);
      expect(find.byKey(const Key('plus-card')), findsOneWidget);
      expect(find.text('Free delivery and extra points from 15 000 FC'), findsOneWidget);
    });
  });

  group('Profile is the one settings page', () {
    setUp(installFakeNetworkImages);
    tearDown(teardownFakeBackend);

    testWidgets('no gear, every setting once, in sentence-case groups', (tester) async {
      await signedInSession(FakeBackend());
      await pump(tester, const AccountProfileScreen(), size: const Size(390, 2600));

      expect(find.byIcon(Icons.settings_outlined), findsNothing);
      for (final heading in ['Activity', 'Preferences', 'Notifications', 'About', 'Delete account']) {
        expect(find.text(heading), findsWidgets, reason: heading);
        expect(find.text(heading.toUpperCase()), findsNothing, reason: '$heading is not shouted');
      }
      for (final key in ['account-personal-information', 'account-language', 'account-appearance', 'account-privacy-policy', 'account-app-version', 'delete-account']) {
        expect(find.byKey(Key(key)), findsOneWidget, reason: key);
      }
      expect(find.text('Language'), findsOneWidget);
      expect(find.text('Appearance'), findsOneWidget);
      expect(find.text('Personal information'), findsOneWidget);
    });
  });

  group('Plus at checkout', () {
    test('a member\'s free delivery and a non-member\'s possible saving are read from the quote', () {
      final member = CartValidation.fromJson(const {
        'branch_id': 'b1',
        'subtotal_centimes': 1700000,
        'delivery_fee_centimes': 200000,
        'total_centimes': 1900000,
        'payable_total_centimes': 1700000,
        'orderable': true,
        'plus': {'member': true, 'applied': true, 'saving_centimes': 200000, 'free_deliveries_left': 3},
      });
      expect(member.plusSavingCentimes, 200000);
      expect(member.plus!.freeDeliveriesLeft, 3);

      final visitor = CartValidation.fromJson(const {
        'branch_id': 'b1',
        'orderable': true,
        'plus': {'member': false, 'applied': false, 'would_save_centimes': 200000},
        'reward_voucher': {'amount_centimes': 150000},
      });
      expect(visitor.plusSavingCentimes, 0);
      expect(visitor.plus!.wouldSaveCentimes, 200000);
      expect(visitor.rewardVoucherCentimes, 150000);
    });
  });
}
