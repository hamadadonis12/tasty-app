import 'dart:async';

import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/browse_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Offer labels (plan F4) and the Reviews tab (plan R6): only what the API
/// sends, nothing when it sends nothing.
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

  const twentyOff = StorefrontOffer(
    id: 'offer-burger20',
    code: 'BURGER20',
    percentBps: 2000,
    label: '20% off',
    kind: 'percent_off',
    conditions: ['Use the code BURGER20 at checkout.', 'On orders of 10 000 FC or more.', 'Until 31/12/2026 23:59.'],
  );
  const firstMeal = StorefrontOffer(
    id: 'offer-firstmeal',
    code: 'FIRSTMEAL',
    amountMinor: 300000,
    label: '3 000 FC off',
    kind: 'amount_off',
    conditions: ['Use the code FIRSTMEAL at checkout.', 'For your first TastyLife order only.'],
  );

  Future<void> pump(WidgetTester tester, Widget child, {Size size = const Size(390, 2600), double textScale = 1}) async {
    tester.view
      ..physicalSize = size
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: MediaQuery(
        data: MediaQueryData(size: size, textScaler: TextScaler.linear(textScale)),
        child: child,
      ),
    ));
    await tester.pump(const Duration(milliseconds: 300));
  }

  /// Burger Lab as production builds it: the listing and its menu.
  Future<Restaurant> burgerLab() async {
    await guestBrowsingSession(backend);
    return (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
  }

  Finder textIn(Key key) => find.descendant(of: find.byKey(key), matching: find.byType(Text));

  group('offer labels (F4)', () {
    testWidgets('a row shows the best offer, and a tap opens every offer with its conditions', (tester) async {
      backend.offersByBranch['branch-burger'] = [twentyOff, firstMeal];
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      final label = find.byKey(const Key('offer-label-r-burger'));
      expect(label, findsOneWidget);
      expect(find.descendant(of: label, matching: find.text('20% off  +1')), findsOneWidget);
      // The others have none, and say nothing about it.
      expect(find.byKey(const Key('offer-label-r-shawar')), findsNothing);

      await tester.ensureVisible(label);
      await tester.tap(label);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('offers-sheet')), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('offer-0-label'))).data, '20% off');
      expect(tester.widget<Text>(find.byKey(const Key('offer-1-label'))).data, '3 000 FC off');
      for (final condition in [...twentyOff.conditions, ...firstMeal.conditions]) {
        expect(find.text(condition), findsOneWidget);
      }
      // Opening the sheet did not open the restaurant.
      expect(find.byType(RestaurantDetailScreen), findsNothing);
    });

    testWidgets('one offer reads without a count, for the eye and the screen reader', (tester) async {
      backend.offersByBranch['branch-burger'] = [twentyOff];
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());

      final label = find.byKey(const Key('offer-label-r-burger'));
      expect(find.descendant(of: label, matching: find.text('20% off')), findsOneWidget);
      expect(tester.getSemantics(label), matchesSemantics(label: 'Offer: 20% off. Show the conditions', isButton: true, hasTapAction: true));
    });

    testWidgets('no offer, no label, on the rows or the menu', (tester) async {
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen());
      expect(find.byKey(const Key('offer-label-r-burger')), findsNothing);
      // The Offers chip on the filter bar uses this icon; a row must not.
      expect(
        find.descendant(of: find.byKey(const Key('restaurant-row-r-burger')), matching: find.byIcon(Icons.local_offer_outlined)),
        findsNothing,
      );

      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      expect(find.byKey(const Key('restaurant-offer-label')), findsNothing);
      expect(find.byIcon(Icons.local_offer_outlined), findsNothing);
    });

    testWidgets('the menu header shows the offer, the menu\'s own when it sends them', (tester) async {
      backend.offersByBranch['branch-burger'] = [twentyOff];
      backend.menuOffers = [firstMeal];
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      expect(textIn(const Key('restaurant-offer-label')).evaluate().map((e) => (e.widget as Text).data), ['3 000 FC off']);

      await tester.tap(find.byKey(const Key('restaurant-offer-label')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('offers-sheet')), findsOneWidget);
      expect(find.text('For your first TastyLife order only.'), findsOneWidget);
    });

    testWidgets('a menu from an older API, without offers, keeps the list\'s', (tester) async {
      backend.offersByBranch['branch-burger'] = [twentyOff];
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));
      expect(find.descendant(of: find.byKey(const Key('restaurant-offer-label')), matching: find.text('20% off')), findsOneWidget);
    });

    test('every offer field is optional, and nothing without a label is kept', () {
      final row = ServiceableRestaurant.fromJson({'id': 'r', 'branch_id': 'b'});
      expect(row.offers, isEmpty);

      final withOffers = ServiceableRestaurant.fromJson({
        'id': 'r',
        'branch_id': 'b',
        'offers': [
          {'label': '20% off', 'kind': 'percent_off', 'conditions': ['Use the code X at checkout.', 7, '  ']},
          {'label': '  '},
          {'kind': 'amount_off'},
          'not an offer',
          {'label': '1 000 FC off'},
        ],
      });
      expect(withOffers.offers.map((o) => o.label), ['20% off', '1 000 FC off']);
      expect(withOffers.offers.first.conditions, ['Use the code X at checkout.']);
      // No kind reads as a percent off (the merged contract); the server's
      // label is still what the row shows.
      expect(withOffers.offers.last.kind, 'percent');
      expect(withOffers.offers.last.conditions, isEmpty);

      expect(BranchMenu.fromJson({'restaurant': {'id': 'r'}}).offers, isNull);
      expect(BranchMenu.fromJson({'restaurant': {'id': 'r', 'offers': []}}).offers, isEmpty);
      expect(ServiceableRestaurant.fromJson({'id': 'r', 'branch_id': 'b', 'offers': 'no'}).offers, isEmpty);
    });

    testWidgets('lays out at 320 px wide with text at 200%', (tester) async {
      const long = StorefrontOffer(
        id: 'offer-bienvenue',
        code: 'BIENVENUE',
        kind: 'amount_off',
        label: 'Réduction de 15 000 FC sur votre première commande',
        conditions: ['Saisissez le code BIENVENUE au moment de payer.', 'Pour une commande de 20 000 FC ou plus.'],
      );
      backend.offersByBranch['branch-burger'] = [long, twentyOff];
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 120);
      backend.deliveryFeeByBranch['branch-burger'] = 200000;
      await guestBrowsingSession(backend);
      await pump(tester, const ImmersiveHomeScreen(), size: const Size(320, 4000), textScale: 2);
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('offer-label-r-burger')), findsOneWidget);

      final restaurant = (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
      await pump(tester, RestaurantDetailScreen(restaurant: restaurant), size: const Size(320, 2400), textScale: 2);
      expect(tester.takeException(), isNull);
      await tester.tap(find.byKey(const Key('restaurant-offer-label')));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('offers-sheet')), findsOneWidget);
    });
  });

  group('the Reviews tab (R6)', () {
    final reviews = RestaurantRatings(
      average: 4.6,
      count: 12,
      comments: [
        RestaurantReview(author: 'Amani K.', score: 5, comment: 'Hot and fast', createdAt: DateTime.utc(2026, 12, 1, 12)),
        RestaurantReview(score: 3, comment: 'The fries were cold', createdAt: DateTime.utc(2026, 11, 28, 12)),
      ],
    );

    Future<void> openReviews(WidgetTester tester, {Size size = const Size(390, 2400), double textScale = 1}) async {
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()), size: size, textScale: textScale);
      // The tab bar scrolls sideways; on a narrow screen with large text
      // the Reviews tab starts past the edge, as a person would find it.
      await tester.ensureVisible(find.byKey(const Key('restaurant-reviews-tab')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('restaurant-reviews-tab')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
    }

    testWidgets('fewer than five ratings: no Reviews tab, and the others still work', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 5.0, count: 4);
      await pump(tester, RestaurantDetailScreen(restaurant: await burgerLab()));

      expect(find.byKey(const Key('restaurant-reviews-tab')), findsNothing);
      expect(find.text('Reviews'), findsNothing);

      await tester.tap(find.text('Info'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('restaurant-reviews')), findsNothing);
      expect(find.byKey(const Key('add-item-wings')), findsNothing);

      await tester.tap(find.text('Menu'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('add-item-wings')), findsOneWidget);
      expect(backend.calls.where((c) => c.startsWith('ratings')), isEmpty);
    });

    testWidgets('five or more: the average, the count and each comment with its writer and day', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 12);
      backend.ratingsByRestaurant['r-burger'] = reviews;
      await openReviews(tester);

      expect(tester.widget<Text>(find.byKey(const Key('reviews-average'))).data, '4.6');
      expect(tester.widget<Text>(find.byKey(const Key('reviews-count'))).data, 'From 12 ratings');
      expect(find.descendant(of: find.byKey(const Key('review-0')), matching: find.text('Amani K.')), findsOneWidget);
      expect(find.descendant(of: find.byKey(const Key('review-0')), matching: find.text('01/12/2026')), findsOneWidget);
      expect(find.descendant(of: find.byKey(const Key('review-0')), matching: find.text('Hot and fast')), findsOneWidget);
      // No name given: nobody is named.
      expect(find.descendant(of: find.byKey(const Key('review-1')), matching: find.text('A TastyLife customer')), findsOneWidget);
      expect(find.byKey(const Key('restaurant-no-reviews')), findsNothing);

      // Read once: going back and forth does not ask again.
      await tester.tap(find.text('Menu'));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('restaurant-reviews-tab')));
      await tester.pumpAndSettle();
      expect(backend.calls.where((c) => c == 'ratings:r-burger').length, 1);
      expect(find.byKey(const Key('review-1')), findsOneWidget);
    });

    testWidgets('ratings without a written word say so', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.2, count: 6);
      backend.ratingsByRestaurant['r-burger'] = const RestaurantRatings(average: 4.2, count: 6);
      await openReviews(tester);

      expect(tester.widget<Text>(find.byKey(const Key('reviews-count'))).data, 'From 6 ratings');
      expect(find.text('No written reviews yet'), findsOneWidget);
    });

    testWidgets('grey rows while they come, then a way to try again when they do not', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 12);
      backend.ratingsByRestaurant['r-burger'] = reviews;
      final hold = Completer<void>();
      backend.holdNextRatings = hold;
      backend.ratingsFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      await openReviews(tester);

      expect(find.byKey(const Key('reviews-loading')), findsOneWidget);
      hold.complete();
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('reviews-failed')), findsOneWidget);
      await tester.tap(find.text('Try again'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('reviews-failed')), findsNothing);
      expect(find.text('Hot and fast'), findsOneWidget);
    });

    test('every ratings field is optional, and an empty comment is not kept', () {
      final empty = RestaurantRatings.fromJson(const {});
      expect(empty.average, isNull);
      expect(empty.count, 0);
      expect(empty.comments, isEmpty);

      final parsed = RestaurantRatings.fromJson({
        'average': 4,
        'count': 9,
        'comments': [
          {'author': 'Amani K.', 'score': 5, 'comment': ' Good ', 'created_at': '2026-12-01T09:00:00+00:00'},
          {'author': '  ', 'score': 9, 'comment': 'Too salty'},
          {'author': 'Nobody', 'comment': '   '},
          'junk',
        ],
      });
      expect(parsed.average, 4.0);
      expect(parsed.comments.map((c) => c.comment), ['Good', 'Too salty']);
      expect(parsed.comments.first.createdAt, DateTime.utc(2026, 12, 1, 9));
      expect(parsed.comments.last.author, isNull);
      expect(parsed.comments.last.score, isNull);
      expect(parsed.comments.last.createdAt, isNull);
    });

    testWidgets('lays out at 320 px wide with text at 200%', (tester) async {
      backend.ratingByBranch['branch-burger'] = (average: 4.6, count: 12);
      backend.ratingsByRestaurant['r-burger'] = reviews;
      await openReviews(tester, size: const Size(320, 2400), textScale: 2);

      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('review-0')), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('reviews-count'))).data, 'From 12 ratings');
    });
  });
}
