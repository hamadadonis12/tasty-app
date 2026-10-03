import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/explore_categories_screen.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/widgets/tasty_brand_logos.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

import '_fake_network_images.dart';

/// The customer chooses how the restaurant list is presented.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    installFakeNetworkImages();
    AppState.instance.resetDemo();
  });

  Finder badgeFor(String id) => find.byWidgetPredicate(
    (w) => w is RestaurantLogoBadge && w.restaurantId == id,
  );

  /// Home, scrolled down to the All Restaurants section.
  Future<void> pumpHomeAtList(WidgetTester tester) async {
    // The list is the backend's answer for the chosen location now, so there
    // has to be one.
    await guestBrowsingSession(FakeBackend());
    addTearDown(teardownFakeBackend);

    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      const MaterialApp(home: ImmersiveHomeScreen(hideBottomNav: true)),
    );
    await tester.pump();

    final outer = tester.state<ScrollableState>(find.byType(Scrollable).first);
    var stalled = 0;
    for (var i = 0; i < 80; i++) {
      if (find.text('All Restaurants').evaluate().isNotEmpty) break;
      final pos = outer.position;
      final next = (pos.pixels + 400).clamp(
        pos.minScrollExtent,
        pos.maxScrollExtent,
      );
      stalled = next == pos.pixels ? stalled + 1 : 0;
      if (stalled > 3) break;
      pos.jumpTo(next);
      await tester.pump();
    }
  }

  test('the list layout is the default and Reset demo restores it', () {
    final s = AppState.instance;
    expect(s.restaurantLayout, RestaurantListLayout.list);

    s.setRestaurantLayout(RestaurantListLayout.card);
    expect(s.restaurantLayout, RestaurantListLayout.card);

    s.resetDemo();
    expect(s.restaurantLayout, RestaurantListLayout.list);
  });

  testWidgets('the toggle offers both views, with the active one marked', (
    tester,
  ) async {
    await pumpHomeAtList(tester);

    for (final label in ['Card view', 'List view']) {
      final option = find.byWidgetPredicate(
        (w) => w is Semantics && w.properties.label == label,
      );
      expect(option, findsOneWidget, reason: 'no "$label" option');

      // Comfortably tappable.
      final size = tester.getSize(option);
      expect(size.width, greaterThanOrEqualTo(44.0));
      expect(size.height, greaterThanOrEqualTo(44.0));
    }

    Semantics optionFor(String label) => tester.widget<Semantics>(
      find.byWidgetPredicate(
        (w) => w is Semantics && w.properties.label == label,
      ),
    );
    expect(optionFor('List view').properties.selected, isTrue);
    expect(optionFor('Card view').properties.selected, isFalse);
  });

  testWidgets('choosing Card view switches the listing, and back again', (
    tester,
  ) async {
    await pumpHomeAtList(tester);

    Finder option(String label) => find.byWidgetPredicate(
      (w) => w is Semantics && w.properties.label == label,
    );

    // Starts as compact rows: no full-width photo card in the listing.
    expect(AppState.instance.restaurantLayout, RestaurantListLayout.list);

    await tester.tap(option('Card view'));
    await tester.pump();
    expect(AppState.instance.restaurantLayout, RestaurantListLayout.card);

    await tester.tap(option('List view'));
    await tester.pump();
    expect(AppState.instance.restaurantLayout, RestaurantListLayout.list);
  });

  testWidgets('the Explore grid follows the same preference', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    AppState.instance.setRestaurantLayout(RestaurantListLayout.card);
    await tester.pumpWidget(
      const MaterialApp(home: ExploreCategoriesScreen()),
    );
    await tester.pump();
    expect(find.byType(SliverGrid), findsOneWidget);

    // Switching to the list view swaps the grid for rows, here too.
    await tester.tap(
      find.byWidgetPredicate(
        (w) => w is Semantics && w.properties.label == 'List view',
      ),
    );
    await tester.pump();
    expect(find.byType(SliverGrid), findsNothing);
    expect(find.byType(SliverList), findsOneWidget);
    expect(find.text('Burgers'), findsWidgets);
  });

  testWidgets('every restaurant keeps its own logo in both views', (
    tester,
  ) async {
    for (final layout in RestaurantListLayout.values) {
      AppState.instance.setRestaurantLayout(layout);
      await pumpHomeAtList(tester);

      for (final r in RestaurantCatalog.all) {
        final badge = badgeFor(r.id);

        /*
         * Scroll until the card is built.
         *
         * Home is a lazy list, so a storefront further down does not exist in
         * the tree yet - and the distance to it changes whenever a section
         * above it appears or disappears, which is how this broke when
         * "Order Again" stopped being shown to guests.
         */
        final outer = tester.state<ScrollableState>(find.byType(Scrollable).first);

        for (var i = 0; i < 40 && badge.evaluate().isEmpty; i++) {
          final position = outer.position;
          final next = (position.pixels + 320)
              .clamp(position.minScrollExtent, position.maxScrollExtent);

          if (next == position.pixels) break;

          position.jumpTo(next);
          await tester.pump();
        }

        expect(
          badge,
          findsWidgets,
          reason: '${r.name} has no logo in ${layout.name} view',
        );
        final image = tester.widget<Image>(
          find.descendant(of: badge.first, matching: find.byType(Image)),
        );
        expect((image.image as AssetImage).assetName, r.logoAsset);
      }
    }
  });
}
