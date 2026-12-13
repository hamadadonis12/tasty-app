import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/features/account/dietary_preferences_screen.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/screens/customer/smart_search_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/dish_details.dart';
import 'package:customer/widgets/dish_marks.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Staging QA Q1 (food safety): allergens and dietary marks saved in the
/// restaurant portal never reached the customer. Cheese Burger, tagged Gluten,
/// Milk and Halal, showed nothing, and with a Milk allergy and "Fits my diet"
/// on, search still listed it.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const cheeseJson = {
    'id': 'item-cheese',
    'name': 'Cheese Burger',
    'price_centimes': 1200000,
    'branch_id': 'branch-burger',
    'allergens': [
      {'code': 'gluten', 'label': 'Gluten'},
      {'code': 'milk', 'label': 'Milk'},
    ],
    'dietary': [
      {'code': 'halal', 'label': 'Halal'},
    ],
  };

  const cheese = MenuItem(
    id: 'item-cheese',
    name: 'Cheese Burger',
    description: '',
    price: 12000,
    image: '',
    allergens: ['Gluten', 'Milk'],
    dietary: ['Halal'],
    markCodes: ['gluten', 'milk', 'halal'],
  );

  group('a dish found by search', () {
    test('keeps its allergens and marks, as words and as codes', () {
      final dish = SearchDish.fromJson(cheeseJson);

      expect(dish.allergens, ['Gluten', 'Milk']);
      expect(dish.dietary, ['Halal']);
      expect(dish.markCodes, ['gluten', 'milk', 'halal']);
      expect(const DietaryPreferences(allergens: {'milk'}).fits(dish.markCodes), isFalse);
    });

    test('the search asks the server to leave out the customer\'s allergens', () async {
      final sent = <http.Request>[];
      final client = ApiClient(
        baseUrl: 'https://example.test/api/v1',
        tokenStore: InMemoryTokenStore(),
        httpClient: MockClient((request) async {
          sent.add(request);
          return http.Response(jsonEncode({'data': {'restaurants': [], 'dishes': [cheeseJson]}}), 200, headers: {'content-type': 'application/json'});
        }),
      );

      final found = (await ApiDiscoveryRepository(client: client).search(query: 'burger', lat: -4.3, lng: 15.3, avoid: {'milk', 'gluten'})).valueOrNull!;

      expect(found.single.markCodes, contains('milk'));
      expect(sent.single.url.queryParameters['avoid[0]'], 'gluten');
      expect(sent.single.url.queryParameters['avoid[1]'], 'milk');
    });
  });

  test('a dish names only the allergens the customer avoids', () {
    expect(cheese.allergensIn(const {'milk'}), ['Milk']);
    expect(cheese.allergensIn(const {'peanuts'}), isEmpty);
    // "halal" is a dietary mark, not an allergen.
    expect(cheese.allergensIn(const {'halal'}), isEmpty);
    expect(cheese.allergensIn(const {}), isEmpty);
  });

  group('on screen', () {
    late FakeBackend backend;

    setUp(() {
      installFakeNetworkImages();
      backend = FakeBackend();
      CartController.instance.clear();
    });

    tearDown(() {
      DietaryPreferencesStore.instance.replace(const DietaryPreferences());
      CartController.instance.clear();
      teardownFakeBackend();
    });

    Future<void> pump(WidgetTester tester, Widget child) async {
      tester.view
        ..physicalSize = const Size(390, 1400)
        ..devicePixelRatio = 1.0;
      addTearDown(tester.view.reset);
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: Scaffold(body: child)));
      await tester.pump();
    }

    testWidgets('the dish sheet shows its marks and allergens, and warns about an allergy', (tester) async {
      await signedInSession(backend);
      DietaryPreferencesStore.instance.replace(const DietaryPreferences(allergens: {'milk'}));
      await pump(tester, const SingleChildScrollView(child: DishDetails(item: cheese)));

      expect(find.text('Halal'), findsOneWidget);
      expect(find.text('Gluten, Milk'), findsOneWidget);
      expect(find.byKey(const Key('dish-allergy-warning')), findsOneWidget);
      expect(find.text('This dish contains Milk, which you told us you avoid.'), findsOneWidget);
    });

    testWidgets('a list row says "Contains Milk" only to someone who avoids milk', (tester) async {
      await signedInSession(backend);
      await pump(tester, const DishMarkBadges(item: cheese));
      expect(find.text('Halal'), findsOneWidget);
      expect(find.byKey(const Key('dish-allergy-badge-item-cheese')), findsNothing);

      DietaryPreferencesStore.instance.replace(const DietaryPreferences(allergens: {'milk'}));
      await tester.pump();
      expect(find.text('Contains Milk'), findsOneWidget);
    });

    testWidgets('"Fits my diet" leaves out a dish only the server found, when it has the allergen', (tester) async {
      backend.searchResults = [SearchDish.fromJson(cheeseJson)];
      await signedInSession(backend);
      DietaryPreferencesStore.instance.replace(const DietaryPreferences(allergens: {'milk'}));
      await pump(tester, const SmartSearchScreen(initialQuery: 'cheese burger'));
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pump();

      // The server was asked to leave milk out...
      expect(backend.calls, contains('search:cheese burger avoid:milk'));
      // ...and the app does not show it even when the server sends it back.
      expect(find.text('Cheese Burger'), findsNothing);

      await tester.tap(find.byKey(const Key('search-diet-only')));
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pump();
      expect(backend.calls.last, 'search:cheese burger');
      expect(find.text('Cheese Burger'), findsOneWidget);
      expect(find.text('Contains Milk'), findsOneWidget);
    });
  });
}
