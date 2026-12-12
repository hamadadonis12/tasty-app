import 'package:driver/app/locale_controller.dart';
import 'dart:async';

import 'package:driver/app/app_config.dart';
import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/features/shell/driver_shell.dart';
import 'package:driver/services/location_service.dart';
import 'package:driver/ui/driver_ui.dart';
import 'package:driver/ui/map_sheet.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

void main() {
  group('the countdown', () {
    testWidgets('counts down from the server deadline', (tester) async {
      var expired = false;
      final now = DateTime.utc(2026, 9, 29, 12);

      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          supportedLocales: LocaleController.supported,
          localizationsDelegates: LocaleController.delegates,
          home: Scaffold(
            body: OfferCountdown(
              expiresAt: now.add(const Duration(seconds: 30)),
              clock: () => now,
              onExpired: () => expired = true,
            ),
          ),
        ),
      );

      expect(find.text('30s'), findsOneWidget);
      expect(expired, isFalse);
    });

    testWidgets('reports expiry once, and only once', (tester) async {
      var expiredCount = 0;
      final now = DateTime.utc(2026, 9, 29, 12);

      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          supportedLocales: LocaleController.supported,
          localizationsDelegates: LocaleController.delegates,
          home: Scaffold(
            body: OfferCountdown(
              // Already past.
              expiresAt: now.subtract(const Duration(seconds: 5)),
              clock: () => now,
              onExpired: () => expiredCount++,
            ),
          ),
        ),
      );

      await tester.pump();
      await tester.pump(const Duration(seconds: 1));
      await tester.pump(const Duration(seconds: 1));

      expect(find.text('0s'), findsOneWidget);
      // Reported once - repeatedly telling the session an offer expired would
      // spam a refetch every second.
      expect(expiredCount, 1);
    });

    testWidgets('the widget cannot extend the deadline', (tester) async {
      final now = DateTime.utc(2026, 9, 29, 12);
      final expiry = now.add(const Duration(seconds: 10));

      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          supportedLocales: LocaleController.supported,
          localizationsDelegates: LocaleController.delegates,
          home: Scaffold(
            body: OfferCountdown(expiresAt: expiry, clock: () => now, onExpired: () {}),
          ),
        ),
      );

      final widget = tester.widget<OfferCountdown>(find.byType(OfferCountdown));

      // The deadline is final and comes from the server. There is no setter,
      // no mutable copy, and nothing in the widget writes to it.
      expect(widget.expiresAt, expiry);
      expect(identical(widget.expiresAt, expiry), isTrue);
    });

    testWidgets('a second offer in the same place still reports running out (DA-10)', (tester) async {
      var expiredCount = 0;
      final now = DateTime.utc(2026, 9, 29, 12);

      Widget host(DateTime expiry) => MaterialApp(
        locale: const Locale('en'),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: Scaffold(
          body: OfferCountdown(expiresAt: expiry, clock: () => now, onExpired: () => expiredCount++),
        ),
      );

      await tester.pumpWidget(host(now.subtract(const Duration(seconds: 1))));
      await tester.pump();
      expect(expiredCount, 1);

      // A different offer, already out of time, takes the same slot.
      await tester.pumpWidget(host(now.subtract(const Duration(seconds: 2))));
      await tester.pump();
      expect(expiredCount, 2);
    });
  });

  group('the offer deadline (DA-03)', () {
    test('comes from the seconds left, so a phone clock that is wrong does not hide the offer', () {
      // The phone thinks it is two minutes later than the server does.
      final phoneNow = DateTime.utc(2026, 9, 29, 12, 2);
      final offer = DispatchOffer.fromJson({
        'id': 'o1',
        'expires_at': DateTime.utc(2026, 9, 29, 12, 0, 45).toIso8601String(),
        'seconds_remaining': 45,
      }, clock: () => phoneNow);

      expect(offer.hasExpired(phoneNow), isFalse);
      expect(offer.remaining(phoneNow), const Duration(seconds: 45));
    });

    test('falls back to the timestamp from an older server', () {
      final now = DateTime.utc(2026, 9, 29, 12);
      final offer = DispatchOffer.fromJson({
        'id': 'o1',
        'expires_at': now.add(const Duration(seconds: 20)).toIso8601String(),
      }, clock: () => now);

      expect(offer.remaining(now), const Duration(seconds: 20));
    });
  });

  group('double tap protection', () {
    testWidgets('accepting twice quickly sends one request', (tester) async {
      final gate = Completer<void>();
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..offersResult = Success([offerFixture()])
        ..acceptResult = Success(deliveryFixture())
        // The first request stays in flight until the test releases it, which
        // is what makes the second tap a genuine double tap rather than two
        // sequential ones.
        ..acceptGate = gate;

      final session = buildSession(repository);
      await session.restore();
      await session.refreshOffers();

      await mount(tester, OfferScreen(offer: session.pendingOffer!), session: session);
      // The card slides up over the map first.
      await tester.pumpAndSettle();

      // Accepting is a swipe; two in a row is the double tap of a swipe.
      await tester.drag(find.byKey(const Key('offer-accept')), const Offset(500, 0));
      await tester.pump();
      await tester.drag(find.byKey(const Key('offer-accept')), const Offset(500, 0), warnIfMissed: false);
      await tester.pump();

      gate.complete();
      await tester.pumpAndSettle();

      expect(repository.calls.where((c) => c.startsWith('accept:')), hasLength(1));
    });

    testWidgets('the accept button is disabled while the request runs', (tester) async {
      final gate = Completer<void>();
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..offersResult = Success([offerFixture()])
        ..acceptResult = Success(deliveryFixture())
        ..acceptGate = gate;

      final session = buildSession(repository);
      await session.restore();
      await session.refreshOffers();

      await mount(tester, OfferScreen(offer: session.pendingOffer!), session: session);
      // The card slides up over the map first.
      await tester.pumpAndSettle();

      await tester.drag(find.byKey(const Key('offer-accept')), const Offset(500, 0));
      await tester.pump();

      final swipe = tester.widget<SwipeToConfirm>(find.byKey(const Key('offer-accept')));

      expect(swipe.onConfirmed, isNull);
      expect(swipe.busy, isTrue);

      gate.complete();
      await tester.pumpAndSettle();
    });
  });

  group('handover entry', () {
    testWidgets('submitting sends the typed code and nothing else', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived');
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery))
        ..handoverResult = Success(deliveryFixture(stage: 'delivered'));

      final session = buildSession(repository);
      await session.restore();

      // A Scaffold, as in the app: the sheet opens over a screen, which is
      // where the "you earned" message appears afterwards (NF-113).
      await mount(
        tester,
        Scaffold(
          body: Builder(
            builder: (context) => TextButton(
              key: const Key('open-handover'),
              onPressed: () => showModalBottomSheet<void>(
                context: context,
                isScrollControlled: true,
                builder: (_) => HandoverSheet(session: session),
              ),
              child: const Text('Open'),
            ),
          ),
        ),
        session: session,
      );
      await tester.tap(find.byKey(const Key('open-handover')));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('handover-code-field')), '4821');
      await tester.tap(find.byKey(const Key('handover-submit')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 500));

      expect(repository.submittedCodes, ['4821']);
      expect(find.byKey(const Key('handover-earned')), findsOneWidget);
    });

    testWidgets('a wrong code clears the field for the next attempt', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived');
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery))
        ..handoverResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.handoverCodeInvalid,
            message: 'That code is not correct.',
            details: {'attempts_remaining': 4},
          ),
        );

      final session = buildSession(repository);
      await session.restore();

      await mount(
        tester,
        Material(child: HandoverSheet(session: session)),
        session: session,
      );
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('handover-code-field')), '0000');
      await tester.tap(find.byKey(const Key('handover-submit')));
      await tester.pumpAndSettle();

      final field = tester.widget<TextField>(find.byKey(const Key('handover-code-field')));

      // Cleared, so the next attempt starts fresh rather than from a
      // half-corrected wrong code.
      expect(field.controller?.text, isEmpty);
      expect(find.textContaining('not correct'), findsOneWidget);
    });

    testWidgets('a locked delivery disables submission entirely', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived', attemptsRemaining: 0, locked: true);
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));

      final session = buildSession(repository);
      await session.restore();

      await mount(
        tester,
        Material(child: HandoverSheet(session: session)),
        session: session,
      );
      await tester.pumpAndSettle();

      final button = tester.widget<FilledButton>(
        find.descendant(
          of: find.byKey(const Key('handover-submit')),
          matching: find.byType(FilledButton),
        ),
      );

      // Even a correct code must fail once locked, so the control is not
      // offered at all.
      expect(button.onPressed, isNull);

      final field = tester.widget<TextField>(find.byKey(const Key('handover-code-field')));
      expect(field.enabled, isFalse);
    });

    testWidgets('the remaining attempts are shown', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived', attemptsRemaining: 2);
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));

      final session = buildSession(repository);
      await session.restore();

      await mount(
        tester,
        Material(child: HandoverSheet(session: session)),
        session: session,
      );
      await tester.pumpAndSettle();

      // The backend's count, not one maintained here - a local tally would
      // only ever disagree with the limit that is actually enforced.
      expect(find.text('2 attempts left'), findsOneWidget);
    });
  });

  group('routing follows the server', () {
    testWidgets('an active delivery outranks everything else', (tester) async {
      final delivery = deliveryFixture(stage: 'toRestaurant');
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(activeDelivery: true))
        ..activityResult = Success(activityFixture(stage: 'toRestaurant', delivery: delivery))
        // An offer is also outstanding; the delivery still wins.
        ..offersResult = Success([offerFixture()]);

      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverShell(), session: session);
      await tester.pumpAndSettle();

      // A driver holding someone's dinner should not be looking at an
      // availability toggle or a new offer.
      expect(find.text('Heading to the restaurant'), findsOneWidget);
      expect(find.byKey(const Key('availability-toggle')), findsNothing);
      expect(find.byKey(const Key('offer-accept')), findsNothing);
    });

    testWidgets('an ended session shows the reason rather than a blank form', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();

      session.handleSessionEnded();

      await mount(tester, const DriverShell(), session: session);
      await tester.pumpAndSettle();

      expect(find.text('Your session has ended'), findsOneWidget);
      expect(find.byKey(const Key('session-expired-signin')), findsOneWidget);
    });
  });

  group('location states', () {
    Future<void> pumpWith(WidgetTester tester, LocationReading reading) async {
      // The server's answer to the report says the fix is not fresh; the app
      // takes freshness from that answer (audit NF-107).
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(freshLocation: false))
        ..locationResult = const Success(DriverLocationStatus(recordedAt: null, isFresh: false, h3Cell: 'x'));
      final session = buildSession(repository, location: FakeLocationService(reading));
      await session.restore();
      await session.updateLocation();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();
    }

    testWidgets('permission denied is explained and recoverable', (tester) async {
      await pumpWith(
        tester,
        const LocationReading(availability: LocationAvailability.permissionDenied),
      );

      expect(find.text('Location permission needed'), findsOneWidget);
      // One row that asks again, not a greyed "Refresh location".
      expect(find.byKey(const Key('allow-location')), findsOneWidget);
      expect(find.text('Allow location'), findsOneWidget);
      expect(find.text('Refresh location'), findsNothing);
    });

    testWidgets('permission denied forever points at Settings', (tester) async {
      await pumpWith(
        tester,
        const LocationReading(availability: LocationAvailability.permissionDeniedForever),
      );

      // Asking again would do nothing; only Settings can undo this.
      expect(find.textContaining('Settings'), findsOneWidget);
      // And the button goes straight there (audit DA-14).
      expect(find.byKey(const Key('open-location-settings')), findsOneWidget);
    });

    test('going online without any position is refused with a reason (DA-14)', () async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(freshLocation: false));
      final session = buildSession(
        repository,
        location: FakeLocationService(
          const LocationReading(availability: LocationAvailability.serviceDisabled),
        ),
      );
      await session.restore();

      await session.setOnline(true);

      expect(repository.calls.where((c) => c.startsWith('availability')), isEmpty);
      expect(session.banner, contains('location'));
    });

    testWidgets('location switched off is distinguished from permission', (tester) async {
      await pumpWith(
        tester,
        const LocationReading(availability: LocationAvailability.serviceDisabled),
      );

      expect(find.text('Location is switched off'), findsOneWidget);
    });

    testWidgets('a stale fix is surfaced even when the device is willing', (tester) async {
      await pumpWith(
        tester,
        const LocationReading(
          availability: LocationAvailability.ready,
          position: DriverPosition(lat: -4.3167, lng: 15.3),
        ),
      );

      // The server decides freshness, and a driver with a stale fix is
      // undispatchable while believing they are available.
      expect(find.text('Location is out of date'), findsOneWidget);
    });

    testWidgets('a simulated position says so on screen', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      final session = buildSession(
        repository,
        location: FakeLocationService(
          const LocationReading(
            availability: LocationAvailability.ready,
            position: DriverPosition(lat: -4.3167, lng: 15.3, isSimulated: true),
          ),
        ),
        config: const AppConfig(
          apiBaseUrl: 'http://test',
          developmentTools: true,
          simulateLocation: true,
        ),
      );
      await session.restore();
      await session.updateLocation();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      // A driver must never be shown a location that was invented for them
      // without being told: a small chip on the map, in plain words.
      expect(find.byKey(const Key('test-location')), findsOneWidget);
      expect(find.text('Test location'), findsOneWidget);
    });
  });

  group('token storage', () {
    test('a token is kept and then removed', () async {
      final store = InMemoryTokenStore();

      expect(await store.read(), isNull);

      await store.write('abc');
      expect(await store.read(), 'abc');

      await store.clear();
      expect(await store.read(), isNull);
    });
  });

  group('offline behaviour', () {
    testWidgets('the dashboard says so when the feed cannot be reached', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..eventsResult = const Failure(
          ApiFailure(code: ApiErrorCode.network, message: 'No connection.'),
        );

      final session = DriverSession(
        repository: repository,
        locationService: FakeLocationService(
          const LocationReading(
            availability: LocationAvailability.ready,
            position: DriverPosition(lat: -4.3167, lng: 15.3),
          ),
        ),
        config: testConfig,
        pollingEnabled: false,
      );
      addTearDown(session.dispose);

      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      // Not an error dialog: being out of signal is normal in this job, and
      // the delivery is unaffected.
      expect(find.byKey(const Key('availability-toggle')), findsOneWidget);
    });
  });

  group('a delivery taken away (DA-08)', () {
    testWidgets('says why, tells a driver with the food what to do, and can be closed', (tester) async {
      final repository = FakeDriverRepository(
        profileResult: Success(profileFixture()),
        activityResult: const Success(
          DriverActivity(
            stage: DeliveryStage.idle,
            stageLabel: 'Waiting for an order',
            ended: EndedDelivery(
              id: 'd-9',
              reassigned: false,
              hadFood: true,
              reason: 'Customer unreachable',
              orderReference: 'TL-1042',
            ),
          ),
        ),
      );
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.text('Delivery TL-1042 was cancelled.'), findsOneWidget);
      expect(find.text('Reason: Customer unreachable'), findsOneWidget);
      expect(find.text('Call operations'), findsOneWidget);

      await tester.ensureVisible(find.text('Understood'));
      await tester.tap(find.text('Understood'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('ended-notice')), findsNothing);
    });
  });
}
