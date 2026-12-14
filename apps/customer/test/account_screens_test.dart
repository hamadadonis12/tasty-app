import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/features/account/data_export.dart';
import 'package:customer/features/account/dietary_preferences_screen.dart';
import 'package:customer/features/favourites/favourites_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/state/favourites_store.dart';
import 'package:customer/state/local_store.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'catalogue_engagement_test.dart' show FakeEngagement;
import 'support/fake_backend.dart';

/// Download my data (TL-042), favourites (TL-048) and dietary preferences
/// (TL-005).
void main() {
  group('Download my data reads like a summary (TL-042)', () {
    final summary = DataExportSummary.fromJson(const {
      'exported_at': '2026-12-11T10:00:00+00:00',
      'profile': {
        'id': '0b5f3c2e-0000-0000-0000-000000000000',
        'name': 'Grace Mbuyi',
        'phone': '+243891234567',
        'email': 'grace@example.cd',
        'loyalty_balance': null,
      },
      'addresses': [
        {'label': 'Home', 'address': '12 Avenue du Commerce', 'lat': -4.3, 'lng': 15.3},
      ],
      'orders': [
        {'reference': 'TL-ABC123', 'restaurant': 'Burger Lab', 'placed_at': '2026-12-01T12:00:00+00:00', 'total_centimes': 1200000, 'currency': 'CDF'},
      ],
      'loyalty': [
        {'reason': 'earned', 'points': 120},
        {'reason': 'redeemed', 'points': -20},
      ],
      'dietary_preferences': {'dietary': ['halal'], 'allergens': ['peanuts']},
    });

    test('in plain words, without ids, coordinates or nulls', () {
      final all = summary.sections.expand((s) => [s.$1, ...s.$2]).join('\n');

      expect(all, contains('Grace Mbuyi'));
      expect(all, contains('Home: 12 Avenue du Commerce'));
      expect(all, contains('TL-ABC123 · Burger Lab'));
      expect(all, contains('Earned: 120'));
      expect(all, contains('Used: 20'));
      expect(all, contains('Halal, Peanuts'));
      expect(all, isNot(contains('0b5f3c2e')));
      expect(all, isNot(contains('null')));
      expect(all, isNot(contains('-4.3')));
      expect(all, isNot(contains('{')));
    });

    test('each order shows what was paid, the checkout tip included (QA Q3)', () {
      final paid = DataExportSummary.fromJson(const {
        'profile': {'name': 'Grace Mbuyi'},
        'orders': [
          {'reference': 'TL-ZKOW5F', 'total_centimes': 2458500, 'tip_centimes': 100000, 'amount_due_centimes': 2558500, 'currency': 'CDF'},
        ],
      });
      expect(paid.orders.single, contains('25 585 FC'));
      expect(paid.orders.single, isNot(contains('24 585')));
    });

    testWidgets('shown on its own screen with a way to share or save it', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: DataExportScreen(summary: summary)));
      await tester.pumpAndSettle();

      expect(find.text('Your details'), findsOneWidget);
      expect(find.textContaining('"'), findsNothing);
      // The share button ends the list: every stored category comes first (QA Q2).
      await tester.scrollUntilVisible(find.byKey(const Key('data-export-share')), 300);
      expect(find.byKey(const Key('data-export-share')), findsOneWidget);
      expect(find.textContaining('"'), findsNothing);
    });
  });

  group('favourites (TL-048)', () {
    setUp(() => CartController.instance.replaceFavorites(const []));
    tearDown(() {
      CartController.instance.replaceFavorites(const []);
      teardownFakeBackend();
    });

    test('a guest\'s favourites are kept on the phone across a restart', () async {
      final memory = MemoryLocalStore();
      var guest = true;
      await GuestFavouritesStore(store: memory).attach(CartController.instance, isGuest: () => guest);

      CartController.instance.toggleFavorite('restaurant-burger');
      await Future<void>.delayed(Duration.zero);
      expect(memory.values[GuestFavouritesStore.key], contains('restaurant-burger'));

      // "Restart": the in-memory set is gone, then read back.
      guest = false;
      CartController.instance.replaceFavorites(const []);
      await GuestFavouritesStore(store: memory).attach(CartController.instance, isGuest: () => guest);
      expect(CartController.instance.isFavorite('restaurant-burger'), isTrue);
    });

    testWidgets('are listed in one place, and an empty list says how to add one', (tester) async {
      await guestBrowsingSession(FakeBackend());
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const FavouritesScreen()));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('favourites-empty')), findsOneWidget);

      final first = CustomerServices.instance.catalogue.restaurants.first;
      CartController.instance.toggleFavorite(first.id);
      CartController.instance.toggleFavorite('somewhere-else');
      await tester.pumpAndSettle();

      expect(find.byKey(Key('favourite-${first.id}')), findsOneWidget);
      expect(find.byKey(const Key('favourites-elsewhere')), findsOneWidget);
    });
  });

  group('dietary preferences (TL-005)', () {
    test('a dish fits only when it is marked for what is needed and carries nothing avoided', () {
      const halal = DietaryPreferences(dietary: {'halal', 'no_pork'}, allergens: {'peanuts'});

      expect(halal.fits(const ['halal']), isTrue);
      expect(halal.fits(const []), isFalse, reason: 'not marked halal');
      expect(halal.fits(const ['halal', 'peanuts']), isFalse);
      expect(halal.fits(const ['halal', 'contains_pork']), isFalse);

      const vegetarian = DietaryPreferences(dietary: {'vegetarian'});
      expect(vegetarian.fits(const ['vegan']), isTrue);
      expect(const DietaryPreferences().fits(const ['contains_pork']), isTrue);
    });

    testWidgets('are chosen and saved with the account', (tester) async {
      installFakeBackend(FakeBackend(), signedIn: true);
      await CustomerServices.instance.session.bootstrap();
      final engagement = FakeEngagement();
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: engagement));
      addTearDown(teardownFakeBackend);
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: FilledButton(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const DietaryPreferencesScreen())),
                child: const Text('Open'),
              ),
            ),
          ),
        ),
      ));
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('diet-halal')));
      await tester.tap(find.byKey(const Key('allergen-peanuts')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('dietary-save')));
      await tester.pumpAndSettle();

      expect(engagement.diet.dietary, {'halal'});
      expect(engagement.diet.allergens, {'peanuts'});
      expect(DietaryPreferencesStore.instance.current?.dietary, {'halal'});
      expect(find.byType(DietaryPreferencesScreen), findsNothing);
    });
  });
}
