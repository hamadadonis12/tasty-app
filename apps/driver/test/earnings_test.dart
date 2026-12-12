import 'dart:async';

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/features/earnings/earnings_screen.dart';
import 'package:driver/ui/driver_ui.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// What the API's GET /driver/earnings answers since RM-49.
Map<String, dynamic> earningsJson({String period = 'today', bool dollars = false}) => {
  'period': period,
  'since': '2026-12-03T23:00:00+00:00',
  'currency': 'CDF',
  'total_centimes': 630000,
  'delivery_count': dollars ? 3 : 2,
  'totals': [
    {
      'currency': 'CDF',
      'earned_centimes': 550000,
      'adjustments_centimes': 80000,
      'total_centimes': 630000,
      'delivery_count': 2,
    },
    if (dollars)
      {
        'currency': 'USD',
        'earned_centimes': 500,
        'adjustments_centimes': 0,
        'total_centimes': 500,
        'delivery_count': 1,
      },
  ],
  'entries': [
    {
      'id': 'e1',
      'delivery_id': 'd1',
      'reference': 'TL-1001',
      'restaurant': 'Burger Lab',
      'amount_centimes': 300000,
      'currency': 'CDF',
      'breakdown': {'base_centimes': 150000, 'distance_centimes': 150000, 'dropoff_grid_distance': 4},
      'earned_at': '2026-12-04T11:00:00+00:00',
    },
    {
      'id': 'e2',
      'delivery_id': 'd2',
      'reference': 'TL-1002',
      'restaurant': "Shawar'Mama",
      'amount_centimes': 250000,
      'currency': 'CDF',
      'breakdown': {'base_centimes': 150000, 'distance_centimes': 100000, 'dropoff_grid_distance': 3},
      'earned_at': '2026-12-04T10:00:00+00:00',
    },
    if (dollars)
      {
        'id': 'e3',
        'reference': 'TL-1003',
        'restaurant': 'Gombe Grill',
        'amount_centimes': 500,
        'currency': 'USD',
        'breakdown': null,
        'earned_at': '2026-12-04T09:00:00+00:00',
      },
  ],
  'adjustments': [
    {
      'id': 'a1',
      'amount_centimes': 100000,
      'currency': 'CDF',
      'reason': 'bonus',
      'reason_label': 'Bonus',
      'created_at': '2026-12-04T12:00:00+00:00',
    },
    {
      'id': 'a2',
      'amount_centimes': -20000,
      'currency': 'CDF',
      'reason': 'penalty',
      'reason_label': 'Penalty',
      'created_at': '2026-12-04T12:30:00+00:00',
    },
  ],
};

/// Earnings answers held open until the test lets each one through.
class _GatedRepository extends FakeDriverRepository {
  final gates = <String, Completer<Result<EarningsSummary>>>{};

  @override
  Future<Result<EarningsSummary>> earnings({String period = 'today'}) {
    calls.add('earnings:$period');
    return (gates[period] = Completer()).future;
  }
}

void main() {
  setUpAll(() => testLocale);

  group('amounts', () {
    test('francs are whole francs, dollars keep their cents', () {
      expect(formatMoney(250000, 'CDF'), '2 500 CDF');
      expect(formatMoney(123456, 'USD'), r'$1 234.56');
      expect(formatMoney(500, 'USD'), r'$5.00');
      expect(formatCdf(1250000), '12 500 CDF');
    });

    test('adjustments are signed, and a penalty is never "- 200"', () {
      expect(formatMoney(100000, 'CDF', signed: true), '+1 000 CDF');
      expect(formatMoney(-20000000, 'CDF', signed: true), '−200 000 CDF');
      expect(formatMoney(-150, 'USD'), r'−$1.50');
    });
  });

  group('the earnings answer', () {
    test('keeps each currency apart, with every delivery and adjustment', () {
      final summary = EarningsSummary.fromJson(earningsJson(dollars: true));

      expect(summary.headline.currency, 'CDF');
      expect(summary.headline.totalCentimes, 630000);
      expect(summary.headline.fromDeliveries, 550000);
      expect(summary.headline.adjustmentsCentimes, 80000);
      expect(summary.otherTotals.single.currency, 'USD');
      expect(summary.otherTotals.single.totalCentimes, 500);

      final first = summary.entries.first;
      expect(first.restaurant, 'Burger Lab');
      expect(first.reference, 'TL-1001');
      expect(first.baseCentimes, 150000);
      expect(first.distanceCentimes, 150000);
      expect(summary.entries.last.currency, 'USD');
      expect(summary.entries.last.baseCentimes, isNull);

      expect(summary.adjustments.map((a) => a.label), ['Bonus', 'Penalty']);
      expect(summary.adjustments.last.amountCentimes, -20000);
    });

    test('an API from before RM-49 still reads as one franc total', () {
      final summary = EarningsSummary.fromJson({
        'period': 'week',
        'total_centimes': 720000,
        'delivery_count': 3,
        'entries': [
          {'id': 'e1', 'amount_centimes': 240000, 'breakdown': [], 'earned_at': '2026-12-04T09:00:00Z'},
        ],
      });

      expect(summary.headline.currency, 'CDF');
      expect(summary.headline.totalCentimes, 720000);
      expect(summary.otherTotals, isEmpty);
      expect(summary.adjustments, isEmpty);
      expect(summary.entries.single.currency, 'CDF');
    });

    test('review F4: the cash the driver holds is read per currency, and is not earnings', () {
      final summary = EarningsSummary.fromJson({
        ...earningsJson(),
        'cash_held_centimes': 1500000,
        'cash_held': [
          {'currency': 'CDF', 'held_centimes': 1500000},
        ],
      });

      expect(summary.cashHeld, {'CDF': 1500000});
      expect(summary.headline.totalCentimes, 630000);
      expect(EarningsSummary.fromJson(earningsJson()).cashHeld, isEmpty);
    });

    test('the history says which currency a payout is in', () {
      final entry = DeliveryHistoryEntry.fromJson({
        'id': 'd1',
        'stage': 'delivered',
        'stage_label': 'Delivered',
        'restaurant': 'Burger Lab',
        'payout_centimes': 500,
        'payout_currency': 'USD',
      });

      expect(entry.payoutCurrency, 'USD');
    });
  });

  group('the period', () {
    test('a completed delivery reloads the period on screen, not today', () async {
      final repository = FakeDriverRepository();
      final session = buildSession(repository);

      await session.refreshEarnings(period: 'week');
      await session.refreshEarnings();

      expect(repository.calls.where((c) => c.startsWith('earnings')), ['earnings:week', 'earnings:week']);
      expect(session.earningsPeriod, 'week');
    });

    test('a slow answer for the period the driver left does not replace the one they chose', () async {
      final repository = _GatedRepository();
      final session = buildSession(repository);

      final today = session.refreshEarnings();
      final month = session.refreshEarnings(period: 'month');

      // Switching clears the old figures rather than showing them under the
      // new period's name.
      expect(session.earnings, isNull);

      repository.gates['month']!.complete(Success(EarningsSummary.fromJson(earningsJson(period: 'month'))));
      await month;
      repository.gates['today']!.complete(
        const Success(EarningsSummary(period: 'today', totalCentimes: 1, deliveryCount: 1, entries: [])),
      );
      await today;

      expect(session.earnings?.period, 'month');
      expect(session.earnings?.totalCentimes, 630000);
    });
  });

  group('the screen', () {
    Future<FakeDriverRepository> show(WidgetTester tester, FakeDriverRepository repository) async {
      repository.profileResult ??= Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();
      await mount(tester, const EarningsScreen(), session: session, size: const Size(390, 2000));
      await tester.pumpAndSettle();
      return repository;
    }

    testWidgets('shows the total, each delivery with its fee, and each adjustment', (tester) async {
      await show(tester, FakeDriverRepository()..earningsResult = Success(EarningsSummary.fromJson(earningsJson())));

      Finder inside(String key, String text) => find.descendant(of: find.byKey(Key(key)), matching: find.text(text));

      expect(find.text('6 300 CDF'), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('earnings-total-amount'))).data, '6 300 CDF');

      // What the total is made of, a line each.
      expect(inside('breakdown-fees', '5 500 CDF'), findsOneWidget);
      expect(inside('breakdown-tips', '0 CDF'), findsOneWidget);
      expect(inside('breakdown-bonuses', '+1 000 CDF'), findsOneWidget);
      expect(inside('breakdown-deductions', '−200 CDF'), findsOneWidget);

      expect(find.byKey(const Key('earning-e1')), findsOneWidget);
      expect(find.text('Burger Lab'), findsOneWidget);
      expect(find.text('3 000 CDF'), findsOneWidget);
      expect(find.text('Base fee 1 500 CDF · Distance 1 500 CDF'), findsOneWidget);

      expect(inside('adjustment-a1', 'Bonus'), findsOneWidget);
      expect(inside('adjustment-a1', '+1 000 CDF'), findsOneWidget);
      expect(inside('adjustment-a2', 'Penalty'), findsOneWidget);
      expect(inside('adjustment-a2', '−200 CDF'), findsOneWidget);

      // How pay is sent, with the way to the account.
      expect(find.byKey(const Key('earnings-payout')), findsOneWidget);
    });

    testWidgets('period tabs, and a bar a day for the week', (tester) async {
      final repository = await show(
        tester,
        FakeDriverRepository()..earningsResult = Success(EarningsSummary.fromJson(earningsJson())),
      );

      // One bar says nothing: no chart for today.
      expect(find.byKey(const Key('earnings-chart')), findsNothing);

      repository.earningsResult = Success(EarningsSummary.fromJson(earningsJson(period: 'week')));
      await tester.tap(find.byKey(const Key('period-week')));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('earnings:week'));
      expect(find.byKey(const Key('earnings-chart')), findsOneWidget);
    });

    testWidgets('dollars are a line of their own, never added to the francs', (tester) async {
      await show(
        tester,
        FakeDriverRepository()..earningsResult = Success(EarningsSummary.fromJson(earningsJson(dollars: true))),
      );

      expect(find.text('6 300 CDF'), findsOneWidget);
      expect(find.text(r'Also earned: $5.00'), findsOneWidget);
      expect(find.text(r'$5.00'), findsOneWidget);
    });

    testWidgets('review F4: shows the cash the driver holds for TastyLife', (tester) async {
      await show(
        tester,
        FakeDriverRepository()
          ..earningsResult = Success(EarningsSummary.fromJson({
            ...earningsJson(),
            'cash_held_centimes': 1500000,
            'cash_held': [
              {'currency': 'CDF', 'held_centimes': 1500000},
            ],
          })),
      );

      // On a card of its own, never read as part of the earnings.
      expect(find.byKey(const Key('earnings-cash-held')), findsOneWidget);
      expect(find.text('Cash to hand in'), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('earnings-cash-amount'))).data, '15 000 CDF');
      expect(find.text('Hand it in at the office. What you have not handed in is taken off your next payments, up to what you earn.'), findsOneWidget);
      // The earnings total is unchanged by it.
      expect(find.text('6 300 CDF'), findsOneWidget);
    });

    testWidgets('no cash held, no cash card', (tester) async {
      await show(tester, FakeDriverRepository()..earningsResult = Success(EarningsSummary.fromJson(earningsJson())));

      expect(find.byKey(const Key('earnings-cash-held')), findsNothing);
    });

    testWidgets('a period with nothing says so', (tester) async {
      await show(tester, FakeDriverRepository());

      expect(find.byKey(const Key('earnings-empty')), findsOneWidget);
      expect(find.text('Nothing earned in this period yet'), findsOneWidget);
      expect(find.text('0 CDF'), findsOneWidget);
    });

    testWidgets('a failed load says so instead of showing nothing earned', (tester) async {
      await show(
        tester,
        FakeDriverRepository()
          ..earningsResult = const Failure(ApiFailure(code: ApiErrorCode.network, message: 'No connection.')),
      );

      expect(find.byKey(const Key('earnings-failed')), findsOneWidget);
      expect(find.text('0 CDF'), findsNothing);
    });

    testWidgets('a failed history says so instead of "no deliveries yet"', (tester) async {
      final repository = _FailingHistory();
      await show(tester, repository);

      expect(find.byKey(const Key('history-failed')), findsOneWidget);
      expect(find.text('No deliveries yet'), findsNothing);
    });

    testWidgets('choosing a period loads that period', (tester) async {
      final repository = await show(tester, FakeDriverRepository());

      await tester.tap(find.text('This week'));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('earnings:week'));
    });
  });
}

class _FailingHistory extends FakeDriverRepository {
  @override
  Future<Result<List<DeliveryHistoryEntry>>> history({int page = 1}) async {
    calls.add('history');
    return const Failure(ApiFailure(code: ApiErrorCode.network, message: 'No connection.'));
  }
}
