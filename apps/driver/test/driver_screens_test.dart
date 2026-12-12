@Tags(['golden'])
library;

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/features/auth/login_screen.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/earnings/earnings_screen.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:driver/features/onboarding/location_permission_screen.dart';
import 'package:driver/features/signup/documents_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/features/shell/driver_shell.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Renders every Driver screen to a PNG.
///
/// These are the review artefacts. They are real renderings of the real
/// widgets with realistic data, produced by the test framework rather than
/// photographed from a device - the simulator cannot be driven by tap
/// (`simctl` has no tap command), so a scripted walkthrough of the live app is
/// not available on this machine.
///
/// Regenerate with:
///   flutter test test/driver_screens_test.dart --update-goldens
void main() {
  Future<void> capture(
    WidgetTester tester,
    String name,
    Widget screen, {
    required DriverSession session,
    Size size = const Size(390, 844),
    double textScale = 1.0,
  }) async {
    await mount(tester, screen, session: session, size: size, textScale: textScale);
    await tester.pumpAndSettle();

    await expectLater(find.byType(MaterialApp), matchesGoldenFile('screens/$name.png'));
  }

  testWidgets('login', (tester) async {
    final session = buildSession(FakeDriverRepository());
    await capture(tester, '01-login', const DriverLoginScreen(), session: session);
  });

  testWidgets('kyc pending', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(kyc: 'pending', online: false));
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '02-kyc-pending', const DriverDashboardScreen(), session: session);
  });

  testWidgets('offline dashboard', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(online: false));
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '03-offline', const DriverDashboardScreen(), session: session);
  });

  testWidgets('online and idle', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '04-online-idle', const DriverDashboardScreen(), session: session);
  });

  testWidgets('new offer', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..offersResult = Success([offerFixture()]);
    final session = buildSession(repository);
    await session.restore();
    await session.refreshOffers();

    await capture(
      tester,
      '05-new-offer',
      OfferScreen(offer: session.pendingOffer!),
      session: session,
    );
  });

  for (final (index, stage) in [
    'assigned',
    'atRestaurant',
    'pickedUp',
    'toCustomer',
    'arrived',
  ].indexed) {
    testWidgets('delivery: $stage', (tester) async {
      final delivery = deliveryFixture(stage: stage);
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(activeDelivery: true))
        ..activityResult = Success(activityFixture(stage: stage, delivery: delivery));
      final session = buildSession(repository);
      await session.restore();

      await capture(
        tester,
        '0${6 + index}-delivery-$stage',
        DeliveryScreen(delivery: delivery),
        session: session,
      );
    });
  }

  testWidgets('handover entry', (tester) async {
    final delivery = deliveryFixture(stage: 'arrived', attemptsRemaining: 4);
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(activeDelivery: true))
      ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));
    final session = buildSession(repository);
    await session.restore();

    await capture(
      tester,
      '11-handover',
      Material(child: HandoverSheet(session: session)),
      session: session,
    );
  });

  testWidgets('delivered', (tester) async {
    final delivery = deliveryFixture(stage: 'delivered');
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..activityResult = Success(activityFixture(stage: 'idle'))
      ..earningsResult = const Success(
        EarningsSummary(period: 'today', totalCentimes: 250000, deliveryCount: 1, entries: []),
      );
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '12-delivered', DeliveryScreen(delivery: delivery), session: session);
  });

  testWidgets('earnings', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..earningsResult = Success(
        EarningsSummary.fromJson({
          'period': 'today',
          'currency': 'CDF',
          'total_centimes': 530000,
          'delivery_count': 2,
          'totals': [
            {
              'currency': 'CDF',
              'earned_centimes': 480000,
              'adjustments_centimes': 50000,
              'total_centimes': 530000,
              'delivery_count': 2,
            },
          ],
          'entries': [
            {
              'id': 'e1',
              'reference': 'TL-DEMO03',
              'restaurant': 'Burger Lab',
              'amount_centimes': 250000,
              'currency': 'CDF',
              'breakdown': {'base_centimes': 150000, 'distance_centimes': 100000},
              'earned_at': '2026-12-04T11:20:00Z',
            },
            {
              'id': 'e2',
              'reference': 'TL-DEMO04',
              'restaurant': "Shawar'Mama",
              'amount_centimes': 230000,
              'currency': 'CDF',
              'breakdown': {'base_centimes': 150000, 'distance_centimes': 80000},
              'earned_at': '2026-12-04T12:05:00Z',
            },
          ],
          'adjustments': [
            {
              'id': 'a1',
              'amount_centimes': 50000,
              'currency': 'CDF',
              'reason_label': 'Bonus',
              'created_at': '2026-12-04T13:00:00Z',
            },
          ],
        }),
      )
      ..historyResult = Success([
        DeliveryHistoryEntry.fromJson({
          'id': 'd1',
          'stage': 'delivered',
          'stage_label': 'Delivered',
          'restaurant': 'Burger Lab',
          'branch': 'Gombe',
          'reference': 'TL-DEMO03',
          'payout_centimes': 250000,
        }),
        DeliveryHistoryEntry.fromJson({
          'id': 'd2',
          'stage': 'delivered',
          'stage_label': 'Delivered',
          'restaurant': "Shawar'Mama",
          'branch': 'Bandal',
          'reference': 'TL-DEMO04',
          'payout_centimes': 230000,
        }),
      ]);
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '13-earnings', const EarningsScreen(), session: session);
  });

  testWidgets('session expired', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
    final session = buildSession(repository);
    await session.restore();
    session.handleSessionEnded();

    await capture(tester, '14-session-expired', const DriverShell(), session: session);
  });

  testWidgets('offline and retrying', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..eventsResult = const Failure(
        ApiFailure(code: ApiErrorCode.network, message: 'No connection. We will keep trying.'),
      );
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '15-offline-state', const DriverDashboardScreen(), session: session);
  });

  testWidgets('large text: offer at 2.0', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..offersResult = Success([offerFixture()]);
    final session = buildSession(repository);
    await session.restore();
    await session.refreshOffers();

    // The case most likely to break, kept as an artefact so a regression is
    // visible in review rather than only in a test name.
    await capture(
      tester,
      '16-offer-320-at-2x',
      OfferScreen(offer: session.pendingOffer!),
      session: session,
      size: const Size(320, 568),
      textScale: 2.0,
    );
  });

  // Added with the redesign (screens 17 to 19). Like the others, make them
  // on the Mac with --update-goldens before they can be compared.
  testWidgets('location explainer', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture(online: false));
    final session = buildSession(
      repository,
      location: FakeLocationService(
        const LocationReading(availability: LocationAvailability.permissionDenied),
        accessState: LocationAccess.notAsked,
      ),
    );
    await session.restore();

    await capture(tester, '17-location-explainer', const LocationPermissionScreen(), session: session);
  });

  testWidgets('documents', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
    repository.uploadedDocuments.addAll(const [
      DriverDocumentStatus(id: 'd1', type: 'id_card', status: 'approved'),
      DriverDocumentStatus(id: 'd2', type: 'licence', status: 'rejected', reviewNote: 'The photo is blurred.'),
      DriverDocumentStatus(id: 'd3', type: 'photo', status: 'pending'),
    ]);
    final session = buildSession(repository);
    await session.restore();

    await capture(tester, '18-documents', const DriverDocumentsScreen(), session: session);
  });

  testWidgets('menu', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture(online: false));
    final session = buildSession(repository);
    await session.restore();

    await mount(tester, const DriverDashboardScreen(), session: session);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('open-menu')));
    await tester.pumpAndSettle();

    await expectLater(find.byType(MaterialApp), matchesGoldenFile('screens/19-menu.png'));
  });
}
