import 'dart:io';

import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/category_restaurants_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/widgets/tasty_brand_logos.dart';
import 'package:customer/widgets/tasty_food_image.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

import '_fake_network_images.dart';

/// The four demo storefronts, and photos only where a restaurant has its own
/// (RM-39).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const expectedRestaurants = [
    'Burger Lab',
    'Shawar’Mama',
    'N’ice Cream',
    'Chocolate Sarayi',
  ];

  group('photos (RM-39)', () {
    test('only the category art is bundled, and all of it is there', () {
      final onDisk = Directory('assets/restaurants')
          .listSync()
          .whereType<File>()
          .map((f) => 'assets/restaurants/${f.uri.pathSegments.last}')
          .toSet();

      expect(onDisk, TastyCategoryArt.all.toSet(),
          reason: 'a bundled photo that no screen uses is dead weight, and one '
              'missing from the list could be shown as a restaurant photo');
    });

    test('every bundled photo a screen names exists', () {
      final named = <String>{};
      for (final f in Directory('lib').listSync(recursive: true).whereType<File>()) {
        if (!f.path.endsWith('.dart')) continue;
        named.addAll(RegExp(r'assets/restaurants/[a-z0-9-]+\.jpg')
            .allMatches(f.readAsStringSync())
            .map((m) => m.group(0)!));
      }
      for (final path in named) {
        expect(File(path).existsSync(), isTrue, reason: 'missing asset: $path');
      }
    });

    test('the demo storefronts carry no photos', () {
      for (final r in RestaurantCatalog.all) {
        expect(r.heroImage, isEmpty, reason: '${r.name} hero');
        for (final m in r.menu) {
          expect(m.image, isEmpty, reason: '${m.name} image');
        }
      }
    });

    test("a dish uses the restaurant's own photo, or none - never a bundled one", () {
      final plain = CatalogueAssembler.menuItem(FakeBackend.burger, 'Burgers', 'burger-lab');
      expect(plain.image, isEmpty);

      final own = CatalogueAssembler.menuItem(
        const MenuItemDto(
          id: 'item-own',
          assetKey: 'bl-cheese-burger-ek',
          name: 'Own photo',
          priceCentimes: 100000,
          available: true,
          modifierGroups: [],
          imageUrl: 'https://cdn.example.com/burger.jpg',
        ),
        'Burgers',
        'burger-lab',
      );
      expect(own.image, 'https://cdn.example.com/burger.jpg');
    });

    testWidgets("no photo: the restaurant's logo on a quiet neutral tile", (tester) async {
      await tester.pumpWidget(const MaterialApp(
        home: Center(
          child: TastyFoodImage(path: '', width: 200, height: 120, logoAsset: TastyLogoAssets.burgerLab),
        ),
      ));

      expect(find.byType(TastyBrandPlaceholder), findsOneWidget);
      final logo = tester.widget<Image>(
        find.descendant(of: find.byType(TastyBrandPlaceholder), matching: find.byType(Image)),
      );
      expect((logo.image as AssetImage).assetName, TastyLogoAssets.burgerLab);
      final box = tester.widget<Container>(
        find.descendant(of: find.byType(TastyBrandPlaceholder), matching: find.byType(Container)).first,
      );
      final scheme = Theme.of(tester.element(find.byType(TastyBrandPlaceholder))).colorScheme;
      expect(box.color, scheme.surfaceContainerHigh);
      expect(box.color, isNot(TastyColors.primary));
    });

    testWidgets("without a logo of its own, TastyLife's mark", (tester) async {
      await tester.pumpWidget(const MaterialApp(
        home: Center(child: TastyFoodImage(path: '', width: 80, height: 80)),
      ));

      final logo = tester.widget<Image>(
        find.descendant(of: find.byType(TastyBrandPlaceholder), matching: find.byType(Image)),
      );
      expect((logo.image as AssetImage).assetName, TastyLogoAssets.tastyLife);
    });
  });

  group('catalogue', () {
    test('contains exactly the four restaurants, in order', () {
      expect(
        RestaurantCatalog.all.map((r) => r.name).toList(),
        expectedRestaurants,
      );
    });

    test('menu sizes match the supplied image sets', () {
      expect(RestaurantCatalog.byId('burger-lab').menu.length, 7);
      expect(RestaurantCatalog.byId('shawarmaman').menu.length, 8);
      expect(RestaurantCatalog.byId('nice-cream').menu.length, 2);
      expect(RestaurantCatalog.byId('chocolate-sarayi').menu.length, 9);
    });

    test('prices stay inside the previous demo range', () {
      for (final r in RestaurantCatalog.all) {
        for (final m in r.menu) {
          expect(m.price, inInclusiveRange(2.00, 32.00),
              reason: '${m.name} is outside the placeholder range');
        }
      }
    });
  });

  group('navigation', () {
    testWidgets('the detail page renders the restaurant it is given',
        (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      for (final restaurant in RestaurantCatalog.all) {
        await withFakeNetworkImages(() async {
          // A unique key per restaurant: without it Flutter updates the same
          // element in place and keeps the previous page's scroll state.
          await tester.pumpWidget(MaterialApp(
            key: ValueKey(restaurant.id),
            theme: TastyTheme.lightTheme,
            home: RestaurantDetailScreen(
              key: ValueKey('detail-${restaurant.id}'),
              restaurant: restaurant,
            ),
          ));
          await tester.pump(const Duration(milliseconds: 600));

          expect(find.textContaining(restaurant.name), findsWidgets,
              reason: 'detail page did not render ${restaurant.name}');
          // And it shows that restaurant's menu, not another's.
          expect(find.text(restaurant.menu.first.name), findsWidgets,
              reason: '${restaurant.name} is missing its own first item');
        });
        while (tester.takeException() != null) {}
      }
    });

    test('no navigation drops the restaurant argument', () {
      // Regression guard. The trending rail used to push
      // `const RestaurantDetailScreen()` with no restaurant, so every card
      // opened the catalogue default. An argument-less construction in a
      // customer screen is that bug returning.
      final offenders = <String>[];
      final dir = Directory('lib/screens/customer');
      for (final f in dir.listSync().whereType<File>()) {
        if (!f.path.endsWith('.dart')) continue;
        // Strip comments so prose describing the old bug is not a match.
        final src = f
            .readAsStringSync()
            .replaceAll(RegExp(r'//[^\n]*'), '')
            .replaceAll(RegExp(r'/\*.*?\*/', dotAll: true), '');
        for (final m in RegExp(r'(const\s+)?RestaurantDetailScreen\(\s*\)')
            .allMatches(src)) {
          offenders.add('${f.path.split('/').last}: ${m.group(0)}');
        }
      }
      expect(offenders, isEmpty,
          reason: 'these push RestaurantDetailScreen with no restaurant, so '
              'they always open the default:\n${offenders.join('\n')}');
    });

    testWidgets('tapping a restaurant card opens that restaurant',
        (tester) async {
      // A real tap-through, on the plain vertical list rather than the home
      // screen's lazily-built horizontal rail (which could be found but not
      // hit reliably).
      await tester.binding.setSurfaceSize(const Size(390, 844));

      // Category listings come from the backend now, so the names on screen
      // are the backend's - down to which apostrophe it spells Shawar'Mama
      // with. Iterating the bundled catalogue would be looking for a name no
      // longer rendered.
      await guestBrowsingSession(FakeBackend());
      addTearDown(teardownFakeBackend);

      for (final restaurant in CustomerServices.instance.catalogue.restaurants) {
        await withFakeNetworkImages(() async {
          await tester.pumpWidget(MaterialApp(
            key: ValueKey('nav-${restaurant.id}'),
            theme: TastyTheme.lightTheme,
            home: const CategoryRestaurantsScreen(
              categoryLabel: 'All',
              // Every catalogue restaurant carries at least one of these
              // cuisine codes (test/support/fake_backend.dart).
              tags: ['burgers', 'lebanese', 'desserts'],
            ),
          ));
          await tester.pumpAndSettle();

          final card = find.text(restaurant.name);
          expect(card, findsWidgets,
              reason: 'no card for ${restaurant.name}');
          await tester.ensureVisible(card.first);
          await tester.pumpAndSettle();
          await tester.tap(card.first);
          await tester.pumpAndSettle();
        });

        final opened = tester.widgetList<RestaurantDetailScreen>(
          find.byType(RestaurantDetailScreen),
        );
        expect(opened, isNotEmpty,
            reason: 'tapping ${restaurant.name} opened nothing');
        expect(opened.first.restaurant.name, restaurant.name,
            reason: 'tapping ${restaurant.name} opened '
                '${opened.first.restaurant.name}');

        while (tester.takeException() != null) {}
      }
    });

    test('byId returns the matching restaurant, not the first', () {
      for (final r in RestaurantCatalog.all) {
        expect(RestaurantCatalog.byId(r.id).name, r.name);
      }
    });
  });
}
