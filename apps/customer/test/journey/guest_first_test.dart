import 'dart:async';

import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/notification_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/main.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/splash_screen_1.dart';
import 'package:customer/services/location_provider.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Launching the app, as somebody who has just installed it.
///
/// The old build put five screens in front of the food: splash, language,
/// permissions, login, address. Somebody who wants to see whether anything
/// nearby delivers had to create an account to find out. These tests hold the
/// line that browsing comes first and an account is only needed to order.
void main() {
  late FakeBackend backend;

  setUp(() {
    backend = FakeBackend();
    CartController.instance.clear();
  });

  tearDown(teardownFakeBackend);

  Future<void> launch(WidgetTester tester, CustomerSession session) async {
    await tester.pumpWidget(
      MaterialApp(home: CustomerBootstrap(session: session)),
    );
    // The splash holds for its own timer; settle past it.
    await tester.pump();
    await tester.pump(const Duration(seconds: 3));
    await tester.pumpAndSettle();
  }

  group('startup', () {
    testWidgets('a guest reaches Home through the splash and nothing else',
        (tester) async {
      final session = installFakeBackend(backend);

      await tester.pumpWidget(MaterialApp(home: CustomerBootstrap(session: session)));
      await tester.pump();

      // The brand still gets its moment.
      expect(find.byType(SplashScreen1), findsOneWidget);

      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();

      expect(find.byType(HomeShell), findsOneWidget);
      expect(session.isGuest, isTrue);
    });

    testWidgets('nothing asks a guest to choose a language, grant permissions '
        'or sign in before browsing', (tester) async {
      final session = installFakeBackend(backend);

      await launch(tester, session);

      // The five-step chain is gone. Each of these would be a wall between
      // someone and the menu they came to look at.
      for (final gone in ['Select language', 'Allow location', 'Verification', 'Get started']) {
        expect(
          find.text(gone),
          findsNothing,
          reason: '"$gone" still stands in front of Home',
        );
      }

      expect(find.byType(HomeShell), findsOneWidget);
    });

    testWidgets('a returning customer is restored without signing in again',
        (tester) async {
      final session = installFakeBackend(backend, signedIn: true);

      await launch(tester, session);

      expect(session.isAuthenticated, isTrue);
      expect(session.addresses, isNotEmpty);
      // The stored token was enough; no code was requested.
      expect(backend.calls, isNot(contains('requestLoginCode')));
    });
  });

  group('what a guest is shown', () {
    test('no saved addresses, no balance, no order, no identity', () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      expect(session.isGuest, isTrue);
      // Not a seeded "Home" and "Work" belonging to nobody.
      expect(session.addresses, isEmpty);
      // Null rather than zero: a zero reads as an account that lost its points.
      expect(session.loyaltyBalance, isNull);
      expect(session.activeOrder, isNull);
      expect(session.profile, isNull);

      expect(AppState.instance.isAuthenticated, isFalse);
      expect(AppState.instance.addresses, isEmpty);
      expect(AppState.instance.name, isEmpty);
      expect(AppState.instance.memberTier, isNull);
    });

    testWidgets('Home shows no "Order Again" for somebody who has never '
        'ordered', (tester) async {
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');

      await tester.binding.setSurfaceSize(const Size(390, 2600));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(
        const MaterialApp(home: ImmersiveHomeScreen(hideBottomNav: true)),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      /*
       * It used to render a seeded dish for everybody - a stranger's past
       * order presented as theirs, with a Reorder button beside it. Found in
       * a screenshot of the real app, on a guest Home.
       */
      expect(find.text('Order Again'), findsNothing);
      expect(find.text('Reorder'), findsNothing);
    });

    test('the header invites a location instead of inventing an address', () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      expect(AppState.instance.hasDeliveryPoint, isFalse);
      expect(AppState.instance.addressLabel, 'Choose delivery location');
      expect(AppState.instance.addressLine, isEmpty);
    });
  });

  group('browsing from a location', () {
    test('a guest can use their current position without saving anything',
        () async {
      final session = installFakeBackend(
        backend,
        location: FixedLocationProvider.at(-4.3167, 15.3000),
      );
      await session.bootstrap();

      final problem = await session.useCurrentLocation();

      expect(problem, isNull);
      expect(session.restaurants, isNotEmpty);
      // Browsing is not an account action: nothing was written.
      expect(session.addresses, isEmpty);
      expect(session.deliveryPoint!.isSaved, isFalse);
    });

    test('a late answer for an old place does not replace the new one (CA-19)', () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      // The first answer (Gombe, which has restaurants) is held back...
      final hold = Completer<void>();
      backend.holdNextRestaurants = hold;
      final first = session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');

      // ...while the customer moves somewhere nobody delivers.
      await session.useTemporaryPoint(lat: -4.40, lng: 15.3, label: 'Far away');
      hold.complete();
      await first;

      expect(session.deliveryPoint!.label, 'Far away');
      expect(session.restaurants, isEmpty);
    });

    test('a refused or disabled location is explained, not swallowed', () async {
      for (final problem in [
        LocationProblem.denied,
        LocationProblem.deniedForever,
        LocationProblem.servicesDisabled,
        LocationProblem.timedOut,
      ]) {
        final session = installFakeBackend(
          backend,
          location: FixedLocationProvider(LocationResult.problem(problem)),
        );
        await session.bootstrap();

        expect(await session.useCurrentLocation(), problem);
        // Home is still browsable; the customer is told, and can type an
        // address instead.
        expect(session.locationProblem, problem);
        expect(session.hasDeliveryPoint, isFalse);
      }
    });

    test('a position too vague to deliver to is refused', () async {
      final session = installFakeBackend(
        backend,
        location: FixedLocationProvider.at(-4.3167, 15.3, accuracyMetres: 4000),
      );
      await session.bootstrap();

      // A 4km-accurate fix is a city, not a doorstep. Accepting it would show
      // restaurants that cannot reach them.
      expect(await session.useCurrentLocation(), LocationProblem.unavailable);
      expect(session.hasDeliveryPoint, isFalse);
    });

    test('changing location removes restaurants that do not serve it', () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');
      expect(session.restaurants, isNotEmpty);

      await session.useTemporaryPoint(lat: -4.40, lng: 15.4, label: 'Far away');

      // Not left on screen from the previous address, where they could still
      // be tapped.
      expect(session.restaurants, isEmpty);
      expect(session.isOutsideCoverage, isTrue);
    });

    test('discovery clears the old list while the new answer loads', () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');
      expect(session.restaurants, isNotEmpty);

      final pending = session.useTemporaryPoint(lat: -4.32, lng: 15.31, label: 'Elsewhere');

      expect(session.discoveryStatus, DiscoveryStatus.loading);
      expect(session.restaurants, isEmpty);

      await pending;
    });

    test('a failed discovery says so rather than showing an empty city',
        () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );

      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');

      expect(session.discoveryStatus, DiscoveryStatus.failed);
      // "We could not load" and "nobody delivers here" are different answers.
      expect(session.isOutsideCoverage, isFalse);
      expect(session.discoveryFailure!.code, ApiErrorCode.network);
    });
  });

  group('the session itself', () {
    test('a revoked token drops to guest and keeps the cart', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      expect(session.isAuthenticated, isTrue);

      CartController.instance.add(
        const CartItem(id: 'i1', name: 'Cheese Burger EK', price: 12.5, image: ''),
      );

      session.onSessionEnded();

      expect(session.isGuest, isTrue);
      expect(session.profile, isNull);
      expect(session.addresses, isEmpty);
      // The cart is the customer's work, not the session's. Losing it because
      // a token expired is losing something they built.
      expect(CartController.instance.items, isNotEmpty);
    });

    test('logging out leaves nothing of the previous customer behind', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      await session.refreshLoyalty();

      await session.logout();

      expect(session.isAuthenticated, isFalse);
      expect(session.profile, isNull);
      expect(session.addresses, isEmpty);
      expect(session.loyaltyBalance, isNull);
      expect(session.activeOrder, isNull);
      // Nothing of theirs is visible to whoever picks up the phone next.
      expect(AppState.instance.name, isEmpty);
      expect(AppState.instance.addresses, isEmpty);
    });

    test('signing out forgets a saved address, coordinates and all (CA-09)',
        () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();

      expect(session.deliveryPoint!.isSaved, isTrue);

      await session.logout();

      // A "current location" built from the saved address was still the
      // previous customer's home. The app asks again instead.
      expect(session.hasDeliveryPoint, isFalse);
    });

    test('signing out forgets what this phone kept about the person (CA-09)',
        () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      await Future<void>.delayed(Duration.zero);

      expect(await AppState.instance.updateProfile(name: 'Didier', email: 'd@example.com'), isNull);
      CartController.instance.toggleFavorite('r1');
      CartController.instance.pushRecentSearch('pizza');
      expect(AppState.instance.name, 'Didier');

      await session.logout();

      expect(AppState.instance.name, isEmpty);
      expect(AppState.instance.email, isEmpty);
      expect(CartController.instance.favoriteCount, 0);
      expect(CartController.instance.recentSearches, isEmpty);
    });

    test('a version the server no longer serves asks for an update (G-116)', () async {
      backend.updateRequired = true;
      final session = installFakeBackend(backend);
      await session.bootstrap();

      expect(session.updateRequired, isTrue);
    });

    test('favourites are saved with the account and come back on sign-in (G-103)', () async {
      backend.favourites.add('restaurant-1');
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      await Future<void>.delayed(Duration.zero);
      await Future<void>.delayed(Duration.zero);

      expect(CartController.instance.isFavorite('restaurant-1'), isTrue);

      CartController.instance.toggleFavorite('restaurant-2');
      await Future<void>.delayed(Duration.zero);
      expect(backend.calls, contains('setFavourite:restaurant-2:true'));
    });

    test('the inbox and its settings are kept with the account (G-112)', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();

      backend.inbox = [
        InboxNotification(id: 'n1', type: 'order.changed', title: 'Order accepted', body: 'TL-1', read: false, createdAt: DateTime(2026, 12, 2)),
      ];
      expect((await session.notifications()).valueOrNull, hasLength(1));

      await session.markNotificationsRead();
      expect(backend.inbox.single.read, isTrue);

      final saved = (await session.updateNotificationSettings(orderUpdates: false)).valueOrNull;
      expect(saved?.orderUpdates, isFalse);
    });

    test('a customer can delete their account from the app (G-61)', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();

      // A code to the phone first (NF-018), then the deletion with it.
      final code = (await session.requestDeletionCode()).valueOrNull;
      final failure = await session.deleteAccount(code: code!);

      expect(failure, isNull);
      expect(session.isGuest, isTrue);
      expect(backend.calls, containsAllInOrder(['requestDeletionCode', 'deleteAccount:123456']));
    });

    test('a customer can download their data (G-128)', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();

      final data = (await session.exportData()).valueOrNull;

      expect(data, isNotNull);
      expect(data!.keys, containsAll(['profile', 'orders', 'addresses', 'loyalty']));
    });

    test('the order list empties when the customer signs out (CA-09)', () async {
      final session = installFakeBackend(backend, signedIn: true);
      await session.bootstrap();
      final orders = CustomerServices.instance.orders;
      await orders.load();
      // Whatever the fake holds, the list must not outlive the account.
      await session.logout();

      expect(orders.orders, isEmpty);
      expect(orders.total, isNull);
    });

    test('signing in does not move a customer who already chose where to eat',
        () async {
      final session = installFakeBackend(backend);
      await session.bootstrap();

      await session.useTemporaryPoint(
        lat: -4.3167,
        lng: 15.3,
        label: 'Office',
        line: 'Boulevard du 30 Juin',
      );

      await session.verifyLoginCode(phone: '+243850000001', code: backend.otp);

      // Quietly swapping to their saved Home behind the sign-in sheet would
      // change where the order they are about to place goes.
      expect(session.deliveryPoint!.label, 'Office');
      expect(session.isAuthenticated, isTrue);
    });
  });
}
