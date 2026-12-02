import 'package:driver/core/result.dart';
import 'package:driver/features/auth/login_screen.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Every Driver screen, at every supported width and text scale.
///
/// 320 and 390 are the phones this is used on; 1.0, 1.3 and 2.0 are the system
/// text sizes a driver might have set. The combination is where layouts break,
/// and it breaks silently - a screenshot at 1.0 looks fine while the Accept
/// button sits below the fold at 2.0.
void main() {
  const sizes = <String, Size>{'320': Size(320, 568), '390': Size(390, 844)};

  const scales = <double>[1.0, 1.3, 2.0];

  late FakeDriverRepository repository;
  late DriverSession session;

  Future<DriverSession> signedIn({String stage = 'idle', dynamic delivery}) async {
    repository = FakeDriverRepository();
    repository.profileResult = Success(profileFixture());
    repository.activityResult = Success(activityFixture(stage: stage, delivery: delivery));
    final s = buildSession(repository);
    await s.restore();
    return s;
  }

  for (final entry in sizes.entries) {
    for (final scale in scales) {
      final label = '${entry.key}px @ ${scale}x';

      testWidgets('login renders at $label', (tester) async {
        repository = FakeDriverRepository();
        session = buildSession(repository);

        await mount(
          tester,
          const DriverLoginScreen(),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
        // The one action must be present, not merely laid out somewhere.
        expect(find.byKey(const Key('login-submit')), findsOneWidget);
      });

      testWidgets('offline dashboard renders at $label', (tester) async {
        repository = FakeDriverRepository();
        repository.profileResult = Success(profileFixture(online: false));
        session = buildSession(repository);
        await session.restore();

        await mount(
          tester,
          const DriverDashboardScreen(),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
        expect(find.byKey(const Key('availability-toggle')), findsOneWidget);
      });

      testWidgets('online dashboard renders at $label', (tester) async {
        session = await signedIn();

        await mount(
          tester,
          const DriverDashboardScreen(),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
      });

      testWidgets('kyc blocked renders at $label', (tester) async {
        repository = FakeDriverRepository();
        repository.profileResult = Success(profileFixture(kyc: 'pending', online: false));
        session = buildSession(repository);
        await session.restore();

        await mount(
          tester,
          const DriverDashboardScreen(),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
        // No action is offered, because there is nothing the driver can do
        // from here - a button that did nothing would be worse than none.
        expect(find.byKey(const Key('availability-toggle')), findsNothing);
      });

      testWidgets('offer renders at $label', (tester) async {
        session = await signedIn();

        await mount(
          tester,
          OfferScreen(offer: offerFixture()),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pump();

        expect(tester.takeException(), isNull);

        // Accept is pinned rather than in the scroll view, so it is reachable
        // at 2.0 on a 320px phone without scrolling.
        expect(find.byKey(const Key('offer-accept')), findsOneWidget);
        expect(find.byKey(const Key('offer-decline')), findsOneWidget);
      });

      for (final stage in ['assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer']) {
        testWidgets('delivery ($stage) renders at $label', (tester) async {
          final fixture = deliveryFixture(stage: stage);
          session = await signedIn(stage: stage, delivery: fixture);

          await mount(
            tester,
            DeliveryScreen(delivery: fixture),
            session: session,
            size: entry.value,
            textScale: scale,
          );
          await tester.pumpAndSettle();

          expect(tester.takeException(), isNull);
          expect(find.byKey(const Key('delivery-advance')), findsOneWidget);
        });
      }

      testWidgets('delivery (arrived) offers the code entry at $label', (tester) async {
        final fixture = deliveryFixture(stage: 'arrived');
        session = await signedIn(stage: 'arrived', delivery: fixture);

        await mount(
          tester,
          DeliveryScreen(delivery: fixture),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);
        // Only a verified code completes a delivery, so the action opens the
        // sheet rather than advancing anything.
        expect(find.byKey(const Key('delivery-handover')), findsOneWidget);
        expect(find.byKey(const Key('delivery-advance')), findsNothing);
      });

      testWidgets('handover sheet renders at $label', (tester) async {
        final fixture = deliveryFixture(stage: 'arrived');
        session = await signedIn(stage: 'arrived', delivery: fixture);

        // In the app this is always inside a modal bottom sheet, which
        // supplies the Material ancestor a TextField needs. Mounted bare here,
        // so the test supplies it.
        await mount(
          tester,
          Material(child: HandoverSheet(session: session)),
          session: session,
          size: entry.value,
          textScale: scale,
        );
        await tester.pumpAndSettle();

        expect(tester.takeException(), isNull);

        // The large, widely-spaced digits are the most likely thing to clip
        // when the system text size is turned up.
        expect(find.byKey(const Key('handover-code-field')), findsOneWidget);
        expect(find.byKey(const Key('handover-submit')), findsOneWidget);
      });
    }
  }
}
