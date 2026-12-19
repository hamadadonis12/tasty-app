import 'package:customer/api/api_error.dart';
import 'package:customer/api/result.dart';
import 'package:customer/data/api_ads_repository.dart';
import 'package:customer/domain/models/ad_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/ads/ads_controller.dart';
import 'package:customer/features/ads/home_ads.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/category_restaurants_screen.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/restaurant_cover.dart';
import 'package:customer/widgets/tasty_food_image.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Restaurant cover photos and promoted banners (owner request, like
/// HungerStation).
class _FakeAds implements AdsRepository {
  PromotedBanners answer = PromotedBanners.empty;
  final List<List<AdEvent>> sent = [];
  final List<String> asked = [];
  bool failSending = false;

  @override
  Future<Result<PromotedBanners>> banners({required double lat, required double lng}) async {
    asked.add('$lat,$lng');
    return Success(answer);
  }

  @override
  Future<Result<void>> sendEvents(List<AdEvent> events) async {
    if (failSending) {
      return const Failure<void>(ApiFailure(code: ApiErrorCode.network, message: 'offline'));
    }
    sent.add(List.of(events));
    return const Success<void>(null);
  }
}

const _sizes = [
  {'width': 1200, 'height': 675, 'jpeg': 'https://cdn.test/c-1200.jpg', 'webp': 'https://cdn.test/c-1200.webp'},
  {'width': 600, 'height': 338, 'jpeg': 'https://cdn.test/c-600.jpg', 'webp': 'https://cdn.test/c-600.webp'},
];

Map<String, dynamic> _adsJson() => {
      'home_carousel': [
        {
          'id': 'ad-1',
          'title': 'Burger week at Burger Lab',
          'placement': 'home_carousel',
          'position': 1,
          'image_url': 'https://cdn.test/b-1200.jpg',
          'image_sizes': [
            {'width': 1200, 'height': 600, 'jpeg': 'https://cdn.test/b-1200.jpg', 'webp': null},
          ],
          'target': {'type': 'restaurant', 'restaurant_id': 'r-burger', 'branch_id': 'branch-burger'},
          'restaurant': {'id': 'r-burger', 'branch_id': 'branch-burger', 'name': 'Burger Lab'},
        },
        {
          'id': 'ad-2',
          'title': 'Desserts tonight',
          'placement': 'home_carousel',
          'position': 2,
          'image_url': 'https://cdn.test/d-1200.jpg',
          'image_sizes': [],
          'target': {'type': 'cuisine', 'cuisine_code': 'desserts', 'cuisine_name': 'Desserts'},
          'restaurant': null,
        },
        {
          'id': 'ad-3',
          'title': '10% off with BURGER10',
          'placement': 'home_carousel',
          'position': 3,
          'image_url': 'https://cdn.test/p-1200.jpg',
          'image_sizes': [],
          'target': {'type': 'promo_code', 'promo_code': 'BURGER10'},
          'restaurant': null,
        },
      ],
      'picked_for_you': [
        {
          'id': 'ad-4',
          'title': 'Chocolate Sarayi, picked for you',
          'placement': 'picked_for_you',
          'position': 0,
          'image_url': null,
          'image_sizes': [],
          'target': {'type': 'restaurant', 'restaurant_id': 'r-sarayi', 'branch_id': 'branch-sarayi'},
          'restaurant': {
            'id': 'r-sarayi',
            'branch_id': 'branch-sarayi',
            'name': 'Chocolate Sarayi',
            'orderable': true,
            'cuisines': [
              {'code': 'desserts', 'name': 'Desserts'},
            ],
            'cover_url': null,
            'cover_sizes': [],
            'logo_url': null,
            'logo_sizes': [],
          },
        },
      ],
    };

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('cover photos', () {
    test('the list entry carries the cover and logo, and a card picks the size it needs', () {
      final entry = ServiceableRestaurant.fromJson({
        'id': 'r-1',
        'branch_id': 'b-1',
        'slug': 'grill-house',
        'name': 'Grill House',
        'branch': 'Gombe',
        'cuisines': [
          {'code': 'pizza', 'name': 'Pizza'},
        ],
        'cover_url': 'https://cdn.test/c-1200.jpg',
        'cover_sizes': _sizes,
        'logo_url': 'https://cdn.test/l-512.jpg',
        'logo_sizes': [],
      });

      expect(entry.coverSizes, hasLength(2));
      expect(entry.logoUrl, 'https://cdn.test/l-512.jpg');

      final restaurant = CatalogueAssembler.restaurant(entry);
      expect(restaurant.heroImage, 'https://cdn.test/c-1200.jpg');
      expect(restaurant.coverFor(600), 'https://cdn.test/c-600.webp');
      expect(restaurant.coverFor(1000), 'https://cdn.test/c-1200.webp');
      expect(restaurant.coverFor(2000), 'https://cdn.test/c-1200.webp');
      expect(restaurant.cuisineCodes, ['pizza']);
    });

    test('a picture that is not https is never loaded', () {
      final entry = ServiceableRestaurant.fromJson({
        'id': 'r-1',
        'branch_id': 'b-1',
        'cover_url': 'http://cdn.test/c.jpg',
        'logo_url': 'file:///etc/passwd',
      });
      expect(entry.coverUrl, isNull);
      expect(entry.logoUrl, isNull);
    });

    test('without a cover, a food photo for the cuisine; the same one every time otherwise', () {
      Restaurant withCuisine(List<String> codes, {String id = 'r-x'}) => Restaurant(
            id: id,
            name: 'X',
            cuisine: '',
            district: '',
            heroImage: '',
            rating: 0,
            reviewCount: 0,
            etaMinutes: 0,
            deliveryFee: 0,
            priceLevel: '',
            menu: const [],
            cuisineCodes: codes,
          );

      expect(CuisineArt.forRestaurant(withCuisine(['burgers'])), 'assets/restaurants/cheese-burger.jpg');
      expect(CuisineArt.forRestaurant(withCuisine(['crepes'])), 'assets/restaurants/crepe-au-chocolat.jpg');
      expect(CuisineArt.forRestaurant(withCuisine(['lebanese'])), 'assets/restaurants/plateau-mix-shawarma.jpg');
      final pizza = CuisineArt.forRestaurant(withCuisine(['pizza'], id: 'r-pizza'));
      expect(CuisineArt.savoury, contains(pizza));
      expect(CuisineArt.forRestaurant(withCuisine(['pizza'], id: 'r-pizza')), pizza);

      // Every photo it may choose is bundled category art.
      for (final art in [...CuisineArt.byCode.values, ...CuisineArt.savoury]) {
        expect(TastyCategoryArt.all, contains(art));
      }
    });

    testWidgets('a card without a cover shows the cuisine photo with the logo on it, never plain orange', (tester) async {
      final restaurant = Restaurant(
        id: 'burger-lab',
        name: 'Burger Lab',
        cuisine: 'Burgers',
        district: 'Gombe',
        heroImage: '',
        rating: 0,
        reviewCount: 0,
        etaMinutes: 0,
        deliveryFee: 0,
        priceLevel: '',
        menu: const [],
        cuisineCodes: const ['burgers'],
      );
      await tester.pumpWidget(MaterialApp(
        home: Center(child: SizedBox(width: 260, height: 146, child: RestaurantCover(restaurant: restaurant))),
      ));

      expect(find.byType(TastyBrandPlaceholder), findsNothing);
      final art = tester.widget<Image>(find.byKey(const Key('restaurant-cover-art-burger-lab')));
      expect((art.image as AssetImage).assetName, 'assets/restaurants/cheese-burger.jpg');
      expect(find.byType(Image), findsNWidgets(2), reason: 'the photo and the logo on it');
    });

    testWidgets('with a cover, the uploaded photo and the uploaded logo', (tester) async {
      await withFakeNetworkImages(() async {
        final restaurant = Restaurant(
          id: 'r-1',
          name: 'Grill House',
          cuisine: 'Grill',
          district: 'Gombe',
          heroImage: 'https://cdn.test/c-1200.jpg',
          rating: 0,
          reviewCount: 0,
          etaMinutes: 0,
          deliveryFee: 0,
          priceLevel: '',
          menu: const [],
          coverUrl: 'https://cdn.test/c-1200.jpg',
          coverSizes: ImageSize.listFrom(_sizes),
          logoUrl: 'https://cdn.test/l-512.jpg',
        );
        await tester.pumpWidget(MaterialApp(
          home: Center(child: SizedBox(width: 260, height: 146, child: RestaurantCover(restaurant: restaurant))),
        ));

        final cover = tester.widget<Image>(find.byKey(const Key('restaurant-cover-r-1')));
        expect((cover.image as NetworkImage).url, 'https://cdn.test/c-600.webp');
        expect(cover.semanticLabel, 'Grill House cover photo');
        expect(
          find.byWidgetPredicate((w) => w is Image && w.image is NetworkImage && (w.image as NetworkImage).url == 'https://cdn.test/l-512.jpg'),
          findsOneWidget,
        );
      });
    });
  });

  group('banners', () {
    test('read from the API shape', () {
      final banners = PromotedBanners.fromJson(_adsJson());

      expect(banners.carousel.map((b) => b.id), ['ad-1', 'ad-2', 'ad-3']);
      expect(banners.carousel.first.target.type, AdTargetType.restaurant);
      expect(banners.carousel.first.target.branchId, 'branch-burger');
      expect(banners.carousel[2].target.promoCode, 'BURGER10');
      expect(banners.pickedForYou.single.restaurant?.cuisines.single.code, 'desserts');
      expect(banners.pickedForYou.single.imageFor(600), isNull);
      // No tracking card in this answer; one when the server sends it.
      expect(banners.orderTracking, isEmpty);
      final withTracking = PromotedBanners.fromJson({
        ..._adsJson(),
        'order_tracking': [
          {'id': 'ad-9', 'title': 'Dessert after lunch?', 'placement': 'order_tracking', 'target': {'type': 'cuisine', 'cuisine_code': 'desserts'}},
        ],
      });
      expect(withTracking.orderTracking.single.id, 'ad-9');
      expect(withTracking.isEmpty, isFalse);
    });

    group('the controller', () {
      late _FakeAds ads;
      late CustomerSession session;
      late AdsController controller;

      setUp(() async {
        ads = _FakeAds()..answer = PromotedBanners.fromJson(_adsJson());
        session = await guestBrowsingSession(FakeBackend());
        controller = AdsController(session: session, repository: ads, flushEvery: const Duration(hours: 1));
      });

      tearDown(() {
        controller.dispose();
        teardownFakeBackend();
      });

      test('reads the banners for where the customer is, and again when they move', () async {
        await controller.load();
        expect(controller.banners.carousel, hasLength(3));
        expect(ads.asked, ['-4.3167,15.3'], reason: 'Gombe, as guestBrowsingSession chose');

        ads.answer = PromotedBanners.empty;
        await session.useTemporaryPoint(lat: -4.32, lng: 15.31, label: 'Elsewhere');
        await Future<void>.delayed(Duration.zero);
        expect(controller.banners.isEmpty, isTrue);
        expect(ads.asked.last, '-4.32,15.31');
      });

      test('counts a banner seen once, every tap, and sends them in batches', () async {
        final banner = PromotedBanners.fromJson(_adsJson()).carousel.first;

        controller.seen(banner);
        controller.seen(banner);
        controller.tapped(banner);
        expect(controller.queued.map((e) => e.kind), [AdEventKind.impression, AdEventKind.tap]);

        await controller.flush();
        expect(ads.sent.single.map((e) => e.toJson()), [
          {'banner_id': 'ad-1', 'kind': 'impression'},
          {'banner_id': 'ad-1', 'kind': 'tap'},
        ]);
        expect(controller.queued, isEmpty);

        // Fifty waiting go at once, without waiting for the timer.
        for (var i = 0; i < 49; i++) {
          controller.tapped(banner);
        }
        controller.tapped(banner);
        await Future<void>.delayed(Duration.zero);
        expect(ads.sent.last, hasLength(AdsController.batchSize));
      });

      test('a batch that could not be sent waits for the next try', () async {
        final banner = PromotedBanners.fromJson(_adsJson()).carousel.first;
        ads.failSending = true;
        controller.tapped(banner);
        await controller.flush();
        expect(controller.queued, hasLength(2));

        ads.failSending = false;
        await controller.flush();
        expect(controller.queued, isEmpty);
        expect(ads.sent.single, hasLength(2));
      });
    });

    group('on Home', () {
      late _FakeAds ads;

      setUp(() => installFakeNetworkImages());

      tearDown(() {
        teardownFakeBackend();
        CartController.instance.clear();
      });

      Future<void> pumpHome(WidgetTester tester) async {
        ads = _FakeAds()..answer = PromotedBanners.fromJson(_adsJson());
        final session = await guestBrowsingSession(FakeBackend());
        CustomerServices.install(CustomerServices(
          config: CustomerServices.instance.config,
          session: session,
          adsRepository: ads,
        ));
        // Created here; its banners arrive during the first pumps.
        expect(CustomerServices.instance.ads, isNotNull);

        await tester.binding.setSurfaceSize(const Size(390, 2600));
        addTearDown(() => tester.binding.setSurfaceSize(null));
        await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const ImmersiveHomeScreen()));
        await tester.pump();
        await tester.pump();
      }

      Future<void> leave(WidgetTester tester) async {
        // Disposes the carousel and its timer, then the banners' send timer,
        // so no timer is left running when the test ends.
        await tester.pumpWidget(const SizedBox());
        teardownFakeBackend();
      }

      testWidgets('the carousel and the "Picked for you" row, each marked Ad', (tester) async {
        await pumpHome(tester);

        expect(find.byKey(const Key('home-ad-carousel')), findsOneWidget);
        expect(find.byKey(const Key('home-picked-for-you')), findsOneWidget);
        expect(find.text('Picked for you'), findsOneWidget);
        expect(find.byKey(const Key('ad-label')), findsWidgets);
        expect(
          find.byWidgetPredicate((w) => w is Semantics && w.properties.label == 'Ad: Burger week at Burger Lab'),
          findsOneWidget,
        );
        expect(
          find.descendant(of: find.byKey(const Key('home-picked-for-you')), matching: find.text('Chocolate Sarayi')),
          findsOneWidget,
        );

        // The first banner and the row's card were seen.
        final queued = CustomerServices.instance.ads!.queued;
        expect(queued.where((e) => e.kind == AdEventKind.impression).map((e) => e.bannerId), containsAll(['ad-1', 'ad-4']));
        await leave(tester);
      });

      testWidgets('turns by itself, and not while touched', (tester) async {
        await pumpHome(tester);
        PageView pages() => tester.widget<PageView>(
              find.descendant(of: find.byKey(const Key('home-ad-carousel')), matching: find.byType(PageView)),
            );
        int page() => pages().controller!.page!.round();

        expect(page(), 0);
        await tester.pump(const Duration(seconds: 5));
        await tester.pump(const Duration(milliseconds: 600));
        expect(page(), 1);

        final gesture = await tester.startGesture(tester.getCenter(find.byKey(const Key('ad-banner-ad-2'))));
        await tester.pump(const Duration(seconds: 6));
        await tester.pump(const Duration(milliseconds: 600));
        expect(page(), 1, reason: 'a finger is on it');
        // Let go without a tap.
        await gesture.cancel();
        await tester.pump(const Duration(milliseconds: 600));
        await leave(tester);
      });

      testWidgets('a restaurant banner opens that restaurant and counts the tap', (tester) async {
        await pumpHome(tester);

        await tester.tap(find.byKey(const Key('ad-banner-ad-1')));
        await tester.pumpAndSettle();

        final opened = tester.widget<RestaurantDetailScreen>(find.byType(RestaurantDetailScreen));
        expect(opened.restaurant.branchId, 'branch-burger');
        expect(
          CustomerServices.instance.ads!.queued.where((e) => e.kind == AdEventKind.tap).map((e) => e.bannerId),
          ['ad-1'],
        );
        await leave(tester);
      });

      testWidgets('a "Picked for you" card opens its restaurant', (tester) async {
        await pumpHome(tester);

        await tester.tap(find.byKey(const Key('ad-banner-ad-4')));
        await tester.pumpAndSettle();

        expect(tester.widget<RestaurantDetailScreen>(find.byType(RestaurantDetailScreen)).restaurant.name, 'Chocolate Sarayi');
        await leave(tester);
      });

      testWidgets('a cuisine banner opens that cuisine, a promo banner shows its code', (tester) async {
        await pumpHome(tester);
        final carousel = tester.widget<PageView>(
          find.descendant(of: find.byKey(const Key('home-ad-carousel')), matching: find.byType(PageView)),
        );

        carousel.controller!.jumpToPage(1);
        await tester.pump();
        await tester.tap(find.byKey(const Key('ad-banner-ad-2')));
        await tester.pumpAndSettle();
        final category = tester.widget<CategoryRestaurantsScreen>(find.byType(CategoryRestaurantsScreen));
        expect(category.tags, ['desserts']);
        Navigator.of(tester.element(find.byType(CategoryRestaurantsScreen))).pop();
        await tester.pumpAndSettle();

        carousel.controller!.jumpToPage(2);
        await tester.pump();
        await tester.tap(find.byKey(const Key('ad-banner-ad-3')));
        await tester.pumpAndSettle();
        expect(find.byKey(const Key('ad-promo-code')), findsOneWidget);
        expect(find.text('BURGER10'), findsOneWidget);
        expect(find.text('Copy code'), findsOneWidget);
        await leave(tester);
      });

      testWidgets('no banners: nothing drawn, and Home is as before', (tester) async {
        ads = _FakeAds();
        final session = await guestBrowsingSession(FakeBackend());
        CustomerServices.install(CustomerServices(config: CustomerServices.instance.config, session: session, adsRepository: ads));
        await tester.binding.setSurfaceSize(const Size(390, 2600));
        addTearDown(() => tester.binding.setSurfaceSize(null));
        await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const ImmersiveHomeScreen()));
        await tester.pump();

        expect(find.byKey(const Key('home-ad-carousel')), findsNothing);
        expect(find.byKey(const Key('home-picked-for-you')), findsNothing);
        expect(find.text('Picked for you'), findsNothing);
        // In the tree, drawing nothing: a sliver with no height is offstage.
        expect(find.byType(HomeAdCarousel, skipOffstage: false), findsOneWidget);
        await leave(tester);
      });
    });
  });
}
