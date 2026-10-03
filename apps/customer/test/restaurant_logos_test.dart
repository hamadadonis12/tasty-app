import 'dart:io';

import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/splash_screen_2.dart';
import 'package:customer/widgets/tasty_brand_logos.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Official partner branding: the logo files, the id → logo mapping, and the
/// badge each restaurant card renders.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('logo assets', () {
    test('every registered logo file exists on disk', () {
      for (final path in TastyLogoAssets.all) {
        expect(
          File(path).existsSync(),
          isTrue,
          reason: 'missing logo asset: $path',
        );
      }
    });

    test('every registered logo loads through the asset bundle', () async {
      for (final path in TastyLogoAssets.all) {
        final data = await rootBundle.load(path);
        expect(
          data.lengthInBytes,
          greaterThan(1000),
          reason: 'logo did not load or is truncated: $path',
        );
      }
    });

    test('logo filenames are normalized lowercase ASCII', () {
      for (final path in TastyLogoAssets.all) {
        final name = path.split('/').last;
        expect(
          RegExp(r'^[a-z0-9.-]+\.png$').hasMatch(name),
          isTrue,
          reason: 'not a normalized lowercase ASCII filename: $name',
        );
      }
    });

    test('every active restaurant has exactly one valid local logo', () {
      for (final r in RestaurantCatalog.all) {
        final logo = r.logoAsset;
        expect(logo, isNotNull, reason: '${r.id} has no logo');
        expect(logo, startsWith('assets/logos/'));
        expect(File(logo!).existsSync(), isTrue);
      }
      // One logo per storefront, and no two share a mark.
      final used = RestaurantCatalog.all.map((r) => r.logoAsset).toList();
      expect(used.toSet().length, used.length);
    });

    test('restaurant ids map to the correct logo', () {
      expect(
        RestaurantCatalog.byId('burger-lab').logoAsset,
        TastyLogoAssets.burgerLab,
      );
      expect(
        RestaurantCatalog.byId('shawarmaman').logoAsset,
        TastyLogoAssets.shawarMama,
      );
      expect(
        RestaurantCatalog.byId('nice-cream').logoAsset,
        TastyLogoAssets.niceCream,
      );
      expect(
        RestaurantCatalog.byId('chocolate-sarayi').logoAsset,
        TastyLogoAssets.chocolateSarayi,
      );
    });

    test('the TastyLife mark is never used as a restaurant logo', () {
      expect(
        TastyLogoAssets.byRestaurantId.values,
        isNot(contains(TastyLogoAssets.tastyLife)),
      );
      for (final r in RestaurantCatalog.all) {
        expect(r.logoAsset, isNot(TastyLogoAssets.tastyLife));
      }
    });

    test('Eric Kayser is preserved as an asset but not in the catalogue', () {
      // The artwork is extracted and bundled...
      expect(File(TastyLogoAssets.ericKayser).existsSync(), isTrue);
      // ...but it belongs to no storefront: there is no Eric Kayser menu or
      // pricing, so it must not appear as a fifth restaurant.
      expect(
        TastyLogoAssets.byRestaurantId.values,
        isNot(contains(TastyLogoAssets.ericKayser)),
      );
      expect(RestaurantCatalog.all.length, 4);
      for (final r in RestaurantCatalog.all) {
        expect(r.name.toLowerCase(), isNot(contains('kayser')));
        expect(r.logoAsset, isNot(TastyLogoAssets.ericKayser));
      }
    });
  });

  group('offline rendering', () {
    testWidgets('a logo badge renders from a local asset, never the network', (
      tester,
    ) async {
      await tester.pumpWidget(
        const MaterialApp(
          home: Scaffold(
            body: RestaurantLogoBadge(
              restaurantId: 'burger-lab',
              restaurantName: 'Burger Lab',
            ),
          ),
        ),
      );

      expect(find.byType(Image), findsOneWidget);
      final image = tester.widget<Image>(find.byType(Image));
      expect(
        image.image,
        isA<AssetImage>(),
        reason: 'branding must not depend on a network image',
      );
      expect((image.image as AssetImage).assetName, TastyLogoAssets.burgerLab);
      expect(image.fit, BoxFit.contain);
    });

    testWidgets('the welcome screen renders the official TastyLife logo', (
      tester,
    ) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await withFakeNetworkImages(() async {
        await tester.pumpWidget(const MaterialApp(home: SplashScreen2()));
        await tester.pump();
      });

      final mark = find.byType(TastyLifeBrandMark);
      expect(mark, findsOneWidget);

      final logo = tester.widget<Image>(
        find.descendant(of: mark, matching: find.byType(Image)),
      );
      expect((logo.image as AssetImage).assetName, TastyLogoAssets.tastyLife);

      // The artwork already spells "TastyLife"; a text label beside it would
      // duplicate the name.
      expect(find.text('TastyLife'), findsNothing);
    });
  });

  group('restaurant cards', () {
    /// Home is a lazy [CustomScrollView]: the restaurant rails are below the
    /// fold and are not built until scrolled to. Scroll the outer list (not a
    /// horizontal rail) until [target] exists.
    Future<void> pumpHomeAndScrollTo(
      WidgetTester tester,
      Finder target,
    ) async {
      // Home now shows the restaurants the backend says serve the chosen
      // location, so there has to be a location and a backend to ask.
      await guestBrowsingSession(FakeBackend());
      addTearDown(teardownFakeBackend);

      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(
          const MaterialApp(home: ImmersiveHomeScreen(hideBottomNav: true)),
        );
        await tester.pump();
        // The scroll position is driven directly rather than by gesture:
        // Home is full of horizontal rails that swallow synthetic drags, and
        // scrollUntilVisible cannot be used because a restaurant's mark
        // appears both in the trending rail and in the All Restaurants list.
        final outer = tester.state<ScrollableState>(
          find.byType(Scrollable).first,
        );
        // maxScrollExtent grows as the sliver list builds, so a single
        // "no progress" frame does not mean the end of the page.
        var stalled = 0;
        for (var i = 0; i < 80 && target.evaluate().isEmpty; i++) {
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
      });
    }

    /// Badges are located by the restaurant they belong to, not by their
    /// semantic label: label lookup needs the semantics tree switched on,
    /// which is asserted separately below.
    Finder badgeFor(String restaurantId) => find.byWidgetPredicate(
      (w) => w is RestaurantLogoBadge && w.restaurantId == restaurantId,
    );

    for (final r in RestaurantCatalog.all) {
      testWidgets('${r.name} renders its own logo on Home', (tester) async {
        final badge = badgeFor(r.id);
        await pumpHomeAndScrollTo(tester, badge);
        expect(badge, findsWidgets, reason: 'no logo badge for ${r.name}');

        // The badge shows that restaurant's mark, not a neighbour's.
        final image = tester.widget<Image>(
          find.descendant(of: badge.first, matching: find.byType(Image)),
        );
        expect((image.image as AssetImage).assetName, r.logoAsset);
      });
    }

    testWidgets('logo, favourite button and price tier never overlap', (
      tester,
    ) async {
      final badge = badgeFor('burger-lab');
      await pumpHomeAndScrollTo(tester, badge);

      final badgeRect = tester.getRect(badge.first);

      /*
       * The price tier on the same card as that badge.
       *
       * Not simply the first one on screen: the list is ordered by the
       * backend now - promoted storefronts lead - so the first "$$" belongs
       * to whichever card happens to be top, and comparing it against another
       * card's badge measures nothing.
       */
      final prices = find.text('\$\$').evaluate().toList();
      expect(prices, isNotEmpty, reason: 'no price tier rendered');

      final priceRect = prices
          .map((e) => tester.getRect(find.byWidget(e.widget)))
          .reduce(
            (a, b) => (a.center.dy - badgeRect.center.dy).abs() <
                    (b.center.dy - badgeRect.center.dy).abs()
                ? a
                : b,
          );
      expect(badgeRect.overlaps(priceRect), isFalse);
      expect(
        priceRect.left,
        greaterThanOrEqualTo(badgeRect.right - 0.5),
        reason: 'the price tier must sit after the logo, not across it',
      );

      // The favourite heart lives on the photo, well clear of the badge.
      for (final heart in find.byIcon(Icons.favorite_border).evaluate()) {
        final heartRect = tester.getRect(find.byWidget(heart.widget));
        expect(
          badgeRect.overlaps(heartRect),
          isFalse,
          reason: 'the favourite button must not overlap the logo badge',
        );
      }
    });

    testWidgets('a card with a logo is still tappable and opens its '
        'restaurant', (tester) async {
      final card = badgeFor('chocolate-sarayi');
      await pumpHomeAndScrollTo(tester, card);
      await tester.tap(card.first, warnIfMissed: false);
      await tester.pumpAndSettle();

      // Landed on that restaurant, not the catalogue default.
      expect(find.text('Chocolate Sarayi'), findsWidgets);
    });

    testWidgets('each badge carries its restaurant name as a semantic label', (
      tester,
    ) async {
      for (final id in ['burger-lab', 'chocolate-sarayi']) {
        final r = RestaurantCatalog.byId(id);
        await pumpHomeAndScrollTo(tester, badgeFor(id));

        // Read the Semantics widget itself rather than the rendered node: a
        // card merges its children into one node, so the badge's label is not
        // addressable on its own there.
        final semantics = tester.widget<Semantics>(
          find
              .descendant(of: badgeFor(id), matching: find.byType(Semantics))
              .first,
        );
        expect(semantics.properties.label, '${r.name} logo');
        expect(semantics.properties.image, isTrue);
      }
    });
  });
}
