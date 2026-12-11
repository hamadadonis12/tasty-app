import 'dart:io';

import 'package:driver/app/app_config.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/delivery/delivery_steps.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/services/navigation_handoff.dart';
import 'package:driver/ui/driver_map.dart';
import 'package:driver/ui/driver_ui.dart';
import 'package:driver/ui/map_sheet.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// The map-first layout: the map, the sheet over it, and what the sheet
/// shows at each step. See docs/map-first.md.
void main() {
  Future<(FakeDriverRepository, DriverSession)> onDelivery(String stage) async {
    final delivery = deliveryFixture(stage: stage);
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(activeDelivery: true))
      ..activityResult = Success(activityFixture(stage: stage, delivery: delivery));
    final session = buildSession(repository);
    await session.restore();
    return (repository, session);
  }

  group('the six steps', () {
    test('each delivery stage has its place, and nothing else does', () {
      expect(deliveryStepFor(DeliveryStage.assigned), DeliveryStep.goToRestaurant);
      expect(deliveryStepFor(DeliveryStage.toRestaurant), DeliveryStep.goToRestaurant);
      expect(deliveryStepFor(DeliveryStage.atRestaurant), DeliveryStep.atRestaurant);
      expect(deliveryStepFor(DeliveryStage.pickedUp), DeliveryStep.pickedUp);
      expect(deliveryStepFor(DeliveryStage.toCustomer), DeliveryStep.goToCustomer);
      expect(deliveryStepFor(DeliveryStage.arrived), DeliveryStep.arrived);
      expect(deliveryStepFor(DeliveryStage.handover), DeliveryStep.handoverCode);

      for (final stage in [
        DeliveryStage.offline,
        DeliveryStage.idle,
        DeliveryStage.offerPending,
        DeliveryStage.delivered,
        DeliveryStage.cancelled,
        DeliveryStage.reassigned,
      ]) {
        expect(deliveryStepFor(stage), isNull, reason: stage.name);
      }
    });

    test('only steps that cannot be taken back are swipes', () {
      expect(needsSwipeToConfirm(DeliveryStage.pickedUp), isTrue);
      expect(needsSwipeToConfirm(DeliveryStage.delivered), isTrue);
      for (final stage in [
        DeliveryStage.toRestaurant,
        DeliveryStage.atRestaurant,
        DeliveryStage.toCustomer,
        DeliveryStage.arrived,
      ]) {
        expect(needsSwipeToConfirm(stage), isFalse, reason: stage.name);
      }
    });
  });

  group('the delivery sheet, step by step', () {
    const expected = {
      'assigned': ('goToRestaurant', 'Step 1 of 6: Go to the restaurant'),
      'toRestaurant': ('goToRestaurant', 'Step 1 of 6: Go to the restaurant'),
      'atRestaurant': ('atRestaurant', 'Step 2 of 6: At the restaurant'),
      'pickedUp': ('pickedUp', 'Step 3 of 6: Picked up'),
      'toCustomer': ('goToCustomer', 'Step 4 of 6: Go to the customer'),
      'arrived': ('arrived', 'Step 5 of 6: Arrived'),
    };

    for (final MapEntry(key: stage, value: (step, words)) in expected.entries) {
      testWidgets('$stage: the step, the server\'s words, and one action', (tester) async {
        final (_, session) = await onDelivery(stage);

        await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
        expect(find.byKey(Key('delivery-step-$step')), findsOneWidget);
        expect(find.text(words), findsOneWidget);
        expect(find.text(session.delivery!.stageLabel), findsOneWidget);

        // Exactly one thing to do next.
        final advance = find.byKey(const Key('delivery-advance'));
        final handover = find.byKey(const Key('delivery-handover'));
        expect(advance.evaluate().length + handover.evaluate().length, 1);

        if (stage == 'atRestaurant') {
          // Collecting the order cannot be undone: a swipe.
          expect(tester.widget(advance), isA<SwipeToConfirm>());
        } else if (stage == 'arrived') {
          expect(handover, findsOneWidget);
        } else {
          expect(tester.widget(advance), isA<DriverPrimaryAction>());
        }
      });
    }

    testWidgets('a finished delivery shows no action at all', (tester) async {
      final (_, session) = await onDelivery('toCustomer');

      await mount(tester, DeliveryScreen(delivery: deliveryFixture(stage: 'delivered')), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('delivery-advance')), findsNothing);
      expect(find.byKey(const Key('delivery-handover')), findsNothing);
      expect(find.byKey(const Key('delivery-navigate')), findsNothing);
    });
  });

  group('swipe to confirm', () {
    testWidgets('a full swipe collects the order', (tester) async {
      final (repository, session) = await onDelivery('atRestaurant');
      repository.advanceResult = Success(deliveryFixture(stage: 'pickedUp'));

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      await tester.drag(find.byKey(const Key('delivery-advance')), const Offset(500, 0));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('advance:pickedUp'));
    });

    testWidgets('a tap or half a swipe does nothing', (tester) async {
      final (repository, session) = await onDelivery('atRestaurant');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('delivery-advance')));
      await tester.pumpAndSettle();
      await tester.drag(find.byKey(const Key('delivery-advance')), const Offset(80, 0));
      await tester.pumpAndSettle();

      expect(repository.calls.where((c) => c.startsWith('advance:')), isEmpty);
    });

    testWidgets('a screen reader can confirm it with a double tap', (tester) async {
      var confirmed = 0;

      await mount(
        tester,
        Scaffold(
          body: Padding(
            padding: const EdgeInsets.all(20),
            child: SwipeToConfirm(label: 'Collected', onConfirmed: () => confirmed++),
          ),
        ),
        session: buildSession(FakeDriverRepository()),
      );

      // The tap a screen reader sends on a double tap.
      final semantics = tester.widget<Semantics>(
        find.descendant(of: find.byType(SwipeToConfirm), matching: find.byType(Semantics)).first,
      );
      expect(semantics.properties.button, isTrue);
      semantics.properties.onTap!();

      expect(confirmed, 1);
    });
  });

  group('navigate, call, help', () {
    testWidgets('before pickup: the restaurant to drive to and to call', (tester) async {
      final (_, session) = await onDelivery('toRestaurant');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      expect(find.byTooltip('Open the restaurant in Google Maps'), findsOneWidget);
      expect(find.byKey(const Key('call-restaurant')), findsOneWidget);
      expect(find.byKey(const Key('call-customer')), findsNothing);
      expect(find.byKey(const Key('delivery-help')), findsOneWidget);
    });

    testWidgets('after pickup: the customer', (tester) async {
      final (_, session) = await onDelivery('toCustomer');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      expect(find.byTooltip('Open the customer in Google Maps'), findsOneWidget);
      expect(find.byKey(const Key('call-customer')), findsOneWidget);
      expect(find.byKey(const Key('call-restaurant')), findsNothing);
    });

    testWidgets('Waze is offered too, with the same destination', (tester) async {
      final (_, session) = await onDelivery('toCustomer');
      final opener = _RecordingOpener();

      await mount(
        tester,
        DeliveryScreen(delivery: session.delivery!, navigation: NavigationHandoff(opener: opener)),
        session: session,
      );
      await tester.pumpAndSettle();

      await tester.ensureVisible(find.byKey(const Key('delivery-navigate-waze')));
      await tester.tap(find.byKey(const Key('delivery-navigate-waze')));
      await tester.pump();

      final uri = opener.opened.single;
      expect(uri.host, 'waze.com');
      expect(uri.queryParameters['ll'], '-4.330000,15.290000');
      expect(uri.queryParameters.containsKey('from'), isFalse);
    });

    testWidgets('Help gathers the ways to reach operations', (tester) async {
      final (repository, session) = await onDelivery('toRestaurant');
      repository.helpResult = const Success('Operations will call you.');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('delivery-help')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('help-sheet')), findsOneWidget);
      expect(find.byKey(const Key('help-call-operations')), findsOneWidget);

      await tester.tap(find.byKey(const Key('help-ask')));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('help:delivery-1'));
      expect(find.text('Operations have been told'), findsOneWidget);
    });
  });

  group('the map', () {
    testWidgets('before pickup: the driver and the restaurant, never the customer', (tester) async {
      final (_, session) = await onDelivery('toRestaurant');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('map-marker-driver')), findsOneWidget);
      expect(find.byKey(const Key('map-marker-restaurant')), findsOneWidget);
      // The backend has not released where the customer is.
      expect(find.byKey(const Key('map-marker-customer')), findsNothing);
    });

    testWidgets('after pickup: the customer too', (tester) async {
      final (_, session) = await onDelivery('toCustomer');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('map-marker-customer')), findsOneWidget);
    });

    test('distances are straight lines, rounded, in the language\'s own way', () {
      const restaurant = DriverMapPoint(-4.3167, 15.3);
      const customer = DriverMapPoint(-4.33, 15.29);

      expect(straightLineMetres(restaurant, customer), closeTo(1848, 30));
      expect(formatDistance(10), '50 m');
      expect(formatDistance(349), '350 m');
      expect(formatDistance(1234), '1.2 km');
      expect(formatDistance(1234, decimalSeparator: ','), '1,2 km');
    });

    test('every point lands inside the visible part of the map', () {
      const points = [DriverMapPoint(-4.3167, 15.3), DriverMapPoint(-4.33, 15.29), DriverMapPoint(-4.30, 15.31)];
      const padding = EdgeInsets.only(top: 100, bottom: 400);
      final frame = MapFrame.fit(points, const Size(390, 844), padding);
      final visible = padding.deflateRect(Offset.zero & const Size(390, 844));

      for (final point in points) {
        expect(visible.contains(frame.toScreen(point)), isTrue);
      }
    });
  });

  group('the sheet', () {
    testWidgets('the handle closes and opens the details', (tester) async {
      final (_, session) = await onDelivery('toRestaurant');

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('map-sheet-details')), findsOneWidget);

      await tester.tap(find.byKey(const Key('map-sheet-handle')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('map-sheet-details')), findsNothing);
      // The step and its action stay.
      expect(find.byKey(const Key('delivery-advance')), findsOneWidget);

      await tester.tap(find.byKey(const Key('map-sheet-handle')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('map-sheet-details')), findsOneWidget);
    });
  });

  group('home', () {
    DriverProfile offlineProfile({bool mustAccept = false}) {
      final base = profileFixture(online: false);
      return DriverProfile(
        id: base.id,
        name: base.name,
        kycStatus: base.kycStatus,
        kycMessage: base.kycMessage,
        isOnline: false,
        hasActiveDelivery: false,
        vehicle: base.vehicle,
        location: base.location,
        mustAcceptAgreement: mustAccept,
      );
    }

    testWidgets('the switch goes online', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(offlineProfile());
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.text('Go online'), findsOneWidget);
      await tester.tap(find.byKey(const Key('availability-toggle')));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('availability:true'));
    });

    testWidgets('with new terms waiting, the switch opens them instead (G-121)', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(offlineProfile(mustAccept: true))
        ..agreementResult = const Success<DriverAgreement?>(
          DriverAgreement(
            version: '2026-12',
            title: 'Conditions des livreurs',
            body: 'Le livreur accepte de livrer les commandes avec soin.',
            accepted: false,
            mustAccept: true,
          ),
        );
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('availability-toggle')));
      await tester.pumpAndSettle();

      expect(find.text('Conditions des livreurs'), findsOneWidget);
      // Not asked to go online: the server would refuse.
      expect(repository.calls.where((c) => c.startsWith('availability')), isEmpty);
    });

    testWidgets('shows the driver on the map and what was earned', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..earningsResult = const Success(
          EarningsSummary(period: 'today', totalCentimes: 530000, deliveryCount: 2, entries: []),
        );
      final session = buildSession(repository);
      await session.restore();
      await session.updateLocation();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('map-marker-driver')), findsOneWidget);
      expect(find.byKey(const Key('earnings-chip')), findsOneWidget);
      expect(find.text('Today  5 300 CDF'), findsOneWidget);
    });

    testWidgets('the menu holds earnings, documents, pay, terms, language and sign out', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('open-menu')));
      await tester.pumpAndSettle();

      for (final key in [
        'menu-earnings',
        'menu-documents',
        'payout-link',
        'menu-terms',
        'language-fr',
        'language-en',
        'language-ln',
        'menu-sign-out',
      ]) {
        expect(find.byKey(Key(key)), findsOneWidget, reason: key);
      }
    });

    testWidgets('a blocked account has no switch and no menu items it cannot use', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture(kyc: 'pending', online: false));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('availability-toggle')), findsNothing);
      expect(find.byKey(const Key('earnings-chip')), findsNothing);
      expect(find.text('Verification in progress'), findsOneWidget);
    });
  });

  group('the offer card', () {
    testWidgets('slides up with the trip, a ring and the two answers', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();
      await session.updateLocation();

      await mount(tester, OfferScreen(offer: offerFixture()), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('offer-route')), findsOneWidget);
      expect(find.text('Burger Lab — Gombe'), findsOneWidget);
      expect(find.text('Kintambo'), findsOneWidget);
      // The test driver stands at the restaurant.
      expect(find.text('50 m from you, in a straight line'), findsOneWidget);
      expect(tester.widget<OfferCountdown>(find.byKey(const Key('offer-countdown'))).ring, isTrue);
      expect(find.byKey(const Key('map-marker-restaurant')), findsOneWidget);

      final accept = tester.getRect(find.byKey(const Key('offer-accept')));
      final decline = tester.getRect(find.byKey(const Key('offer-decline')));
      expect(accept.height, greaterThanOrEqualTo(DriverMetrics.largeTouchTarget));
      expect(accept.height, greaterThan(decline.height));
      expect(accept.bottom, lessThanOrEqualTo(844));
    });
  });

  group('street map or drawn map', () {
    test('no Maps key unless the build says so', () {
      expect(AppConfig.fromEnvironment().googleMapsConfigured, isFalse);
    });

    testWidgets('without a key the app draws its own map', (tester) async {
      await tester.pumpWidget(
        const StreetMapAvailability(
          enabled: false,
          child: Directionality(
            textDirection: TextDirection.ltr,
            child: DriverMap(
              markers: [
                DriverMapMarker(kind: DriverMapMarkerKind.driver, point: DriverMapPoint(-4.3167, 15.3), label: 'You'),
              ],
            ),
          ),
        ),
      );

      expect(find.byKey(const Key('driver-map')), findsOneWidget);
      expect(find.byKey(const Key('street-map')), findsNothing);
      expect(find.byKey(const Key('map-marker-driver')), findsOneWidget);
    });

    testWidgets('nothing above the screens means no key, as in every other test', (tester) async {
      late bool enabled;
      await tester.pumpWidget(
        Builder(
          builder: (context) {
            enabled = StreetMapAvailability.enabledOf(context);
            return const SizedBox();
          },
        ),
      );
      expect(enabled, isFalse);
    });

    test('the key comes from configuration that is not committed', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      expect(manifest, contains('android:name="com.google.android.geo.API_KEY"'));
      expect(manifest, contains(r'android:value="${googleMapsApiKey}"'));

      final plist = File('ios/Runner/Info.plist').readAsStringSync();
      expect(plist, matches(RegExp(r'<key>GoogleMapsApiKey</key>\s*<string>\$\(GOOGLE_MAPS_API_KEY\)</string>')));

      final ignored = File('.gitignore').readAsStringSync();
      expect(ignored, contains('/android/local.properties'));
      expect(ignored, contains('/ios/Flutter/Maps.xcconfig'));
    });
  });

  test('the sheet keeps its sizes for the map to fit around', () {
    expect(DriverMapSheet.openFraction, greaterThan(DriverMapSheet.closedFraction));
  });
}

class _RecordingOpener implements UrlOpener {
  final opened = <Uri>[];

  @override
  Future<bool> open(Uri url) async {
    opened.add(url);
    return true;
  }
}
