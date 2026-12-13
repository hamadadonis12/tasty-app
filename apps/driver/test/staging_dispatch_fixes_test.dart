import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/domain/models/pending_action.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/offers/offer_screen.dart';
import 'package:driver/ui/driver_ui.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// The driver-app findings of the staging test report: money says "FC"
/// (D13), the offer tells the truth about the food and the pay (D4, D5),
/// a cash order asks for the money before the code (D3), and the tries-left
/// count follows the server (D2).
void main() {
  group('D13: francs read FC', () {
    test('as on every other TastyLife screen', () {
      expect(formatMoney(2558500, 'CDF'), '25 585 FC');
      expect(formatCdf(150000), '1 500 FC');
      expect(formatMoney(1299, 'USD'), r'$12.99');
    });
  });

  group('D4, D5: the offer', () {
    test('reads whether the food is ready and the tip', () {
      final offer = offerFixture(foodReady: true, tipCentimes: 100000);

      expect(offer.pickup.foodReady, isTrue);
      expect(offer.pickup.preparationMinutes, isNull);
      expect(offer.tipCentimes, 100000);
      expect(offer.tipCurrency, 'CDF');
      expect(offer.payoutCurrency, 'CDF');
    });

    testWidgets('says the food is ready and shows fee + tip', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..offersResult = Success([offerFixture(foodReady: true, tipCentimes: 100000)]);
      final session = buildSession(repository);
      await session.restore();
      await session.refreshOffers();

      await mount(tester, OfferScreen(offer: session.pendingOffer!), session: session);
      await tester.pumpAndSettle();

      expect(find.text('Food is ready'), findsOneWidget);
      expect(find.textContaining('Kitchen needs about'), findsNothing);
      // 2 500 FC fee + 1 000 FC tip.
      expect(find.text('2 500 FC'), findsOneWidget);
      expect(find.text('+ 1 000 FC tip · 3 500 FC in all'), findsOneWidget);
    });

    testWidgets('food still cooking keeps the kitchen time, no tip line without a tip', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..offersResult = Success([offerFixture()]);
      final session = buildSession(repository);
      await session.restore();
      await session.refreshOffers();

      await mount(tester, OfferScreen(offer: session.pendingOffer!), session: session);
      await tester.pumpAndSettle();

      expect(find.textContaining('Kitchen needs about'), findsOneWidget);
      expect(find.byKey(const Key('offer-tip')), findsNothing);
    });
  });

  group('D3: cash before the code', () {
    testWidgets('the code waits until the driver confirms the cash, and the amount is sent', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived', cashToCollectCentimes: 2558500);
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery))
        ..handoverResult = Success(deliveryFixture(stage: 'delivered'));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, Material(child: HandoverSheet(session: session)), session: session);
      await tester.pumpAndSettle();

      expect(find.text('I collected 25 585 FC in cash'), findsOneWidget);
      final field = tester.widget<TextField>(find.byKey(const Key('handover-code-field')));
      expect(field.enabled, isFalse);

      await tester.ensureVisible(find.byKey(const Key('handover-cash-collected')));
      await tester.tap(find.byKey(const Key('handover-cash-collected')));
      await tester.pumpAndSettle();
      expect(tester.widget<TextField>(find.byKey(const Key('handover-code-field'))).enabled, isTrue);

      await tester.enterText(find.byKey(const Key('handover-code-field')), '5479');
      await tester.ensureVisible(find.byKey(const Key('handover-submit')));
      await tester.tap(find.byKey(const Key('handover-submit')));
      await tester.pumpAndSettle();

      expect(repository.submittedCodes, ['5479']);
      expect(repository.submittedCash, [2558500]);
    });

    testWidgets('an order already paid asks nothing about cash', (tester) async {
      final delivery = deliveryFixture(stage: 'arrived');
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, Material(child: HandoverSheet(session: session)), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('handover-cash-collected')), findsNothing);
      expect(tester.widget<TextField>(find.byKey(const Key('handover-code-field'))).enabled, isTrue);
    });

    test('a code kept offline keeps the confirmed cash with it', () {
      final action = PendingAction.fromJson(
        PendingAction(
          key: 'k-1',
          kind: PendingActionKind.handover,
          deliveryId: 'delivery-1',
          code: '5479',
          cashCollectedCentimes: 2558500,
          queuedAt: DateTime.utc(2026, 12, 13),
        ).toJson(),
      )!;

      expect(action.cashCollectedCentimes, 2558500);
    });
  });

  group('D2: tries left follow the server', () {
    test('a newer delivery from the server replaces a refused code\'s count', () async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'arrived', delivery: deliveryFixture(stage: 'arrived')));
      final session = buildSession(repository);
      await session.restore();

      repository.handoverResult = const Failure(
        ApiFailure(code: ApiErrorCode.handoverCodeInvalid, message: 'That code is not correct.', details: {'attempts_remaining': 4}),
      );
      await session.submitHandoverCode('0000');
      expect(session.handoverAttemptsRemaining, 4);

      // An administrator unlocked it: the server says 5 again. The app used
      // to keep the lower figure for good.
      repository.activityResult = Success(
        activityFixture(stage: 'arrived', delivery: deliveryFixture(stage: 'arrived', attemptsRemaining: 5)),
      );
      await session.reconnect();
      expect(session.handoverAttemptsRemaining, 5);
    });
  });

  test('the offer model keeps working with an older server', () {
    final offer = DispatchOffer.fromJson({'id': 'o1', 'seconds_remaining': 30, 'pickup': {'preparation_minutes': 20}});

    expect(offer.pickup.foodReady, isFalse);
    expect(offer.pickup.preparationMinutes, 20);
    expect(offer.tipCentimes, 0);
  });
}
