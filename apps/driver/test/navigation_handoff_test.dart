import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/services/location_service.dart';
import 'package:driver/services/navigation_handoff.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Handing the driving over to Google Maps.
///
/// TastyLife does not draw routes, and the honest way to say so is to open the
/// map the driver already uses. Two things have to hold: the destination must
/// follow the stage the backend says the delivery is at, and leaving for
/// another app must not quietly end TastyLife's own tracking - a customer
/// watching a stalled marker has been told something false.
void main() {
  group('where it sends the driver', () {
    test('the restaurant, until the order has been collected', () {
      for (final stage in ['assigned', 'toRestaurant', 'atRestaurant']) {
        final target = navigationTargetFor(deliveryFixture(stage: stage));

        expect(target, isNotNull, reason: stage);
        expect(target!.leg, NavigationLeg.toRestaurant, reason: stage);
        // Burger Lab, Gombe.
        expect(target.lat, -4.3167);
        expect(target.lng, 15.3);
      }
    });

    test('the customer, once it is on the bike', () {
      for (final stage in ['pickedUp', 'toCustomer', 'arrived']) {
        final target = navigationTargetFor(deliveryFixture(stage: stage));

        expect(target, isNotNull, reason: stage);
        expect(target!.leg, NavigationLeg.toCustomer, reason: stage);
        expect(target.lat, -4.33);
        expect(target.lng, 15.29);
      }
    });

    test('never the customer before the backend has released the address', () {
      // The backend sends an area and no coordinates until pickup. If this
      // ever pointed at the customer it would mean the app had obtained an
      // address it is not allowed to have.
      final target = navigationTargetFor(deliveryFixture(stage: 'toRestaurant'));

      expect(target!.leg, NavigationLeg.toRestaurant);
    });

    test('nowhere, when the party arrived without coordinates', () {
      final delivery = ActiveDelivery.fromJson({
        'id': 'delivery-1',
        'stage': 'assigned',
        'stage_label': 'Order assigned',
        'pickup': {'restaurant': 'Burger Lab', 'branch': 'Gombe'},
        'dropoff': {'area': 'Kintambo'},
        'order': {'reference': 'TL-DEMO01', 'items': <dynamic>[]},
        'handover': {'required': true, 'attempts_remaining': 5, 'locked': false},
      });

      expect(navigationTargetFor(delivery), isNull);
    });

    test('nowhere, once the delivery is over', () {
      for (final stage in ['delivered', 'cancelled', 'reassigned']) {
        expect(
          navigationTargetFor(deliveryFixture(stage: stage)),
          isNull,
          reason: stage,
        );
      }
    });
  });

  group('the link', () {
    test('asks Google Maps for driving directions to the coordinates', () {
      final target = navigationTargetFor(deliveryFixture(stage: 'pickedUp'))!;
      final uri = target.googleMapsUri;

      expect(uri.scheme, 'https');
      expect(uri.host, 'www.google.com');
      expect(uri.queryParameters['destination'], '-4.330000,15.290000');
      expect(uri.queryParameters['travelmode'], 'driving');
    });

    test('carries no origin, so the driver’s position is not sent along', () {
      final uri = navigationTargetFor(deliveryFixture(stage: 'pickedUp'))!.googleMapsUri;

      expect(uri.queryParameters.containsKey('origin'), isFalse);
    });
  });

  group('opening it', () {
    test('hands the destination to the phone', () async {
      final opener = _RecordingOpener();
      final handoff = NavigationHandoff(opener: opener);

      final result = await handoff.start(deliveryFixture(stage: 'assigned'));

      expect(result.opened, isTrue);
      expect(opener.opened.single.queryParameters['destination'], '-4.316700,15.300000');
    });

    test('says so when the phone cannot open it', () async {
      final handoff = NavigationHandoff(opener: _RecordingOpener(succeeds: false));

      final result = await handoff.start(deliveryFixture(stage: 'assigned'));

      expect(result.outcome, NavigationHandoffOutcome.couldNotOpen);
    });

    test('opens nothing when there is no delivery', () async {
      final opener = _RecordingOpener();

      final result = await NavigationHandoff(opener: opener).start(null);

      expect(result.outcome, NavigationHandoffOutcome.noDestination);
      expect(opener.opened, isEmpty);
    });
  });

  group('on the delivery screen', () {
  /// Bring the navigate button into view.
  ///
  /// It sits in the scrolling list beside the address it opens, and a long
  /// customer block can push it past the bottom of a 390x844 screen - where
  /// the list has not built it yet, so it is genuinely absent from the tree
  /// rather than merely off screen.
  Future<void> scrollToNavigate(WidgetTester tester) => tester.scrollUntilVisible(
    find.byKey(const Key('delivery-navigate')),
    220,
    scrollable: find.byType(Scrollable).first,
  );

    testWidgets('offers the restaurant before pickup', (tester) async {
      final session = buildSession(FakeDriverRepository());
      final delivery = deliveryFixture(stage: 'toRestaurant');

      await mount(
        tester,
        DeliveryScreen(delivery: delivery),
        session: session,
      );

      await scrollToNavigate(tester);

      expect(find.text('Open the restaurant in Google Maps'), findsOneWidget);
    });

    testWidgets('offers the customer once it is collected', (tester) async {
      final session = buildSession(FakeDriverRepository());

      await mount(
        tester,
        DeliveryScreen(delivery: deliveryFixture(stage: 'toCustomer')),
        session: session,
      );

      await scrollToNavigate(tester);

      expect(find.text('Open the customer in Google Maps'), findsOneWidget);
    });

    testWidgets('tapping it opens that stop', (tester) async {
      final session = buildSession(FakeDriverRepository());
      final opener = _RecordingOpener();

      await mount(
        tester,
        DeliveryScreen(
          delivery: deliveryFixture(stage: 'toCustomer'),
          navigation: NavigationHandoff(opener: opener),
        ),
        session: session,
      );

      await scrollToNavigate(tester);
      await tester.tap(find.byKey(const Key('delivery-navigate')));
      await tester.pump();

      expect(opener.opened.single.queryParameters['destination'], '-4.330000,15.290000');
    });

    testWidgets('says plainly that the position may stop updating', (tester) async {
      final session = buildSession(FakeDriverRepository());

      await mount(
        tester,
        DeliveryScreen(delivery: deliveryFixture(stage: 'toCustomer')),
        session: session,
      );

      await scrollToNavigate(tester);

      // The limitation is on the screen beside the button, not in a README
      // nobody reading it will see.
      expect(find.text(NavigationHandoff.backgroundLimitation), findsOneWidget);
    });
  });

  group('tracking survives it', () {
    // Plain tests, not widget tests: a live heartbeat is a pending timer, and
    // the widget binding fails any test that ends with one. Here the pending
    // timer is the thing being asserted.
    test('the heartbeat is still running after the hand-off', () async {
      final repository = FakeDriverRepository(profileResult: Success(profileFixture()));

      // A real heartbeat: polling on, and an interval long enough that the
      // test is observing the timer rather than racing it.
      final session = DriverSession(
        repository: repository,
        locationService: FakeLocationService(
          const LocationReading(
            availability: LocationAvailability.ready,
            position: DriverPosition(lat: -4.3167, lng: 15.3),
          ),
        ),
        config: testConfig,
        locationInterval: const Duration(minutes: 5),
      );
      addTearDown(session.dispose);

      await session.setOnline(true);
      expect(session.isReportingLocation, isTrue);

      final opener = _RecordingOpener();
      await NavigationHandoff(opener: opener).start(deliveryFixture(stage: 'toCustomer'));

      // Nothing about leaving for another app stops TastyLife. If this ever
      // fails, a customer is watching a marker that has stopped moving while
      // the app tells them the driver is on the way.
      expect(opener.opened, hasLength(1));
      expect(session.isReportingLocation, isTrue);
    });

    test('coming back sends a position at once, not an interval later', () async {
      final repository = FakeDriverRepository(profileResult: Success(profileFixture()));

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
        locationInterval: const Duration(minutes: 5),
      );
      addTearDown(session.dispose);

      await session.signIn(identifier: '+243900000001', password: 'x');
      await session.setOnline(true);

      repository.calls.clear();
      await session.reconnect();

      // The phone suspended this isolate while the driver was in Google Maps,
      // so the server's last fix is however old the absence was. Dispatch
      // skips a stale driver, which looks like the app being broken.
      expect(
        repository.calls.where((c) => c.startsWith('location:')),
        hasLength(1),
      );
    });
  });
}

class _RecordingOpener implements UrlOpener {
  _RecordingOpener({this.succeeds = true});

  final bool succeeds;
  final opened = <Uri>[];

  @override
  Future<bool> open(Uri url) async {
    opened.add(url);
    return succeeds;
  }
}
