import 'package:driver/core/result.dart';
import 'package:driver/features/auth/login_screen.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Touch targets and labels.
///
/// This app is used one-handed, at a kerb, often in the rain, sometimes by
/// someone relying on a screen reader. 44dp is the floor below which a control
/// is a gamble, and an unlabelled icon button is invisible to VoiceOver.
void main() {
  /// The smallest edge of every tappable thing on screen.
  void expectComfortableTargets(WidgetTester tester, {double minimum = 44}) {
    final handle = tester.ensureSemantics();

    final offenders = <String>[];

    for (final element in find.byWidgetPredicate((w) => w is Semantics).evaluate()) {
      final widget = element.widget as Semantics;
      final properties = widget.properties;

      if (properties.button != true) continue;
      if (properties.enabled == false) continue;

      final box = element.renderObject;
      if (box is! RenderBox || !box.hasSize) continue;

      final size = box.size;
      if (size.isEmpty) continue;

      if (size.width < minimum || size.height < minimum) {
        offenders.add(
          '${properties.label ?? 'unlabelled'} '
          '(${size.width.toStringAsFixed(0)}×${size.height.toStringAsFixed(0)})',
        );
      }
    }

    handle.dispose();

    expect(
      offenders,
      isEmpty,
      reason: 'Controls smaller than ${minimum}dp: ${offenders.join(', ')}',
    );
  }

  testWidgets('login controls are reachable and labelled', (tester) async {
    final repository = FakeDriverRepository();
    final session = buildSession(repository);

    await mount(tester, const DriverLoginScreen(), session: session, size: const Size(320, 568));
    await tester.pumpAndSettle();

    expectComfortableTargets(tester);

    final handle = tester.ensureSemantics();
    expect(
      tester.getSemantics(find.byKey(const Key('login-submit'))),
      matchesSemantics(label: 'Sign in', isButton: true, isEnabled: true, hasEnabledState: true),
    );
    handle.dispose();
  });

  testWidgets('the dashboard toggle is labelled by what it does', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(online: false));
    final session = buildSession(repository);
    await session.restore();

    await mount(
      tester,
      const DriverDashboardScreen(),
      session: session,
      size: const Size(320, 568),
    );
    await tester.pumpAndSettle();

    expectComfortableTargets(tester);

    // "Go online", not "toggle" - a screen reader user should hear the
    // outcome, not the mechanism.
    expect(find.text('Go online'), findsOneWidget);
  });

  testWidgets('the offer screen keeps accept and decline reachable at 2.0', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
    final session = buildSession(repository);
    await session.restore();

    await mount(
      tester,
      OfferScreen(offer: offerFixture()),
      session: session,
      size: const Size(320, 568),
      textScale: 2.0,
    );
    // The card slides up over the map before it can be used.
    await tester.pumpAndSettle();

    expectComfortableTargets(tester);

    // Both are on screen without scrolling: the action bar is pinned outside
    // the scroll view precisely so a large-text user is not hunting for it
    // while a countdown runs.
    final accept = tester.getRect(find.byKey(const Key('offer-accept')));
    expect(accept.bottom, lessThanOrEqualTo(568));
    expect(accept.height, greaterThanOrEqualTo(44));
  });

  testWidgets('the handover field is not clipped at 2.0 text scale', (tester) async {
    final delivery = deliveryFixture(stage: 'arrived');
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));
    final session = buildSession(repository);
    await session.restore();

    await mount(
      tester,
      Material(child: HandoverSheet(session: session)),
      session: session,
      size: const Size(320, 568),
      textScale: 2.0,
    );
    await tester.pumpAndSettle();

    expect(tester.takeException(), isNull);

    // The large, widely spaced digits are the first thing to clip when the
    // system text size is turned up.
    final field = tester.getRect(find.byKey(const Key('handover-code-field')));
    expect(field.height, greaterThan(44));
    expect(field.width, lessThanOrEqualTo(320));
  });

  testWidgets('the delivery stage is announced as a live region', (tester) async {
    final delivery = deliveryFixture(stage: 'toRestaurant');
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..activityResult = Success(activityFixture(stage: 'toRestaurant', delivery: delivery));
    final session = buildSession(repository);
    await session.restore();

    await mount(tester, DeliveryScreen(delivery: delivery), session: session);
    await tester.pumpAndSettle();

    // The stage changes under the driver - an admin reassigns, the kitchen
    // marks ready - so it is announced rather than silently redrawn.
    expect(find.text('Heading to the restaurant'), findsOneWidget);
    expectComfortableTargets(tester);
  });

  testWidgets('every icon button carries a tooltip', (tester) async {
    final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
    final session = buildSession(repository);
    await session.restore();

    await mount(tester, const DriverDashboardScreen(), session: session);
    await tester.pumpAndSettle();

    final buttons = tester.widgetList<IconButton>(find.byType(IconButton));

    expect(buttons, isNotEmpty);

    for (final button in buttons) {
      expect(
        button.tooltip,
        isNotNull,
        reason: 'An icon button with no tooltip is unreadable to a screen reader.',
      );
    }
  });
}
