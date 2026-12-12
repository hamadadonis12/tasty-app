import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_ops_models.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/features/earnings/earnings_screen.dart';
import 'package:driver/features/heatmap/busy_areas.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Driver cash limit, demand map and next payout (enterprise gaps B2).
///
/// The "Hand in cash" banner, the busy-areas layer and its list, and the
/// next-payout line, each from the server's answer and left out when the
/// server sends nothing.

/// What GET /driver/cash answers for a driver over the limit.
Map<String, dynamic> cashJson({String level = 'over'}) => {
  'level': level,
  'currency': 'CDF',
  'held_minor': level == 'over' ? 12000000 : 9000000,
  'limit_minor': 10000000,
  'warning_minor': 8000000,
  'over_by_minor': level == 'over' ? 2000000 : 0,
  'to_hand_in_minor': level == 'over' ? 4000000 : 1000000,
  'not_counted': <dynamic>[],
  'cash_orders_paused': level == 'over',
  'used_percent': level == 'over' ? 100 : 90,
  'held': [
    {'currency': 'CDF', 'held_minor': level == 'over' ? 12000000 : 9000000},
  ],
  'hand_in': {
    'note': 'Bureau TastyLife, avenue du Commerce, Gombe. 8 h - 18 h.',
    'how': 'Bring the cash to a TastyLife agent.',
    'support_phone': '+243897005500',
    'support_whatsapp': null,
  },
};

/// What GET /driver/demand answers: one area busy now near Gombe, one
/// usually busy in Limete.
Map<String, dynamic> demandJson() => {
  'generated_at': '2026-12-10T18:30:00+00:00',
  'refresh_seconds': 180,
  'resolution': 7,
  'radius_m': 1220,
  'waiting_orders': 4,
  'cells': [
    {'cell': '87838e32cffffff', 'lat': -4.3667, 'lng': 15.3667, 'level': 3, 'now': true},
    {'cell': '87838e328ffffff', 'lat': -4.3170, 'lng': 15.3010, 'level': 1, 'now': false},
  ],
};

void main() {
  group('reading the server', () {
    test('cash status, with every field the banner uses', () {
      final status = CashStatus.fromJson(cashJson());

      expect(status.level, CashLevel.over);
      expect(status.needsHandIn, isTrue);
      expect(status.cashOrdersPaused, isTrue);
      expect(status.toHandInCentimes, 4000000);
      expect(status.usedPercent, 100);
      expect(status.handInNote, startsWith('Bureau TastyLife'));
      expect(CashStatus.fromJson({'level': 'none'}).needsHandIn, isFalse);
      expect(CashStatus.fromJson({'level': 'something new'}).level, CashLevel.none);
    });

    test('demand map, with levels kept between 1 and 3', () {
      final map = DemandMap.fromJson({
        ...demandJson(),
        'cells': [
          {'cell': 'a', 'lat': 1, 'lng': 2, 'level': 9, 'now': true},
        ],
      });

      expect(map.areas.single.level, 3);
      expect(map.areas.single.busyNow, isTrue);
      expect(map.radiusMetres, 1220);
      expect(map.waitingOrders, 4);
    });

    test('next payout from the earnings, and none from an older server', () {
      final summary = EarningsSummary.fromJson({
        'period': 'today',
        'total_centimes': 0,
        'delivery_count': 0,
        'entries': <dynamic>[],
        'next_payout': {
          'schedule': 'weekly',
          'next_statement_at': '2026-12-14T02:00:00+00:00',
          'covers_from': '2026-12-07T00:00:00+01:00',
          'covers_to': '2026-12-14T00:00:00+01:00',
          'paid_within_days': null,
          'waiting': {'number': 'DRV-2026-0001', 'net_minor': 4500000, 'currency': 'CDF', 'period_end': '2026-12-07T23:00:00+00:00'},
        },
      });

      expect(summary.nextPayout?.nextStatementAt, DateTime.utc(2026, 12, 14, 2));
      expect(summary.nextPayout?.paidWithinDays, isNull);
      expect(summary.nextPayout?.waiting?.number, 'DRV-2026-0001');
      expect(EarningsSummary.fromJson({'period': 'today'}).nextPayout, isNull);
    });

    test('busy areas nearest first with a position, busiest first without', () {
      final map = DemandMap.fromJson(demandJson());

      final near = busyAreasInOrder(map, const DriverPosition(lat: -4.3167, lng: 15.3));
      expect(near.first.area.cell, '87838e328ffffff');
      expect(near.first.metres, lessThan(500));

      final busiest = busyAreasInOrder(map, null);
      expect(busiest.first.area.cell, '87838e32cffffff');
      expect(busiest.first.metres, isNull);
    });
  });

  group('hand in cash', () {
    testWidgets('over the limit: the banner says cash orders are paused, how much, and where', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false))
        ..cashResult = Success(CashStatus.fromJson(cashJson()));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('hand-in-cash')), findsOneWidget);
      expect(find.text('Hand in cash'), findsOneWidget);
      expect(find.text('120 000 CDF held of 100 000 CDF'), findsOneWidget);
      expect(find.textContaining('Cash orders are paused'), findsOneWidget);
      expect(find.text('Hand in 40 000 CDF to be back under the warning amount.'), findsOneWidget);
      expect(find.byKey(const Key('hand-in-cash-where')), findsOneWidget);
      expect(find.byKey(const Key('hand-in-cash-progress')), findsOneWidget);
      expect(repository.calls, contains('cash'));
    });

    testWidgets('close to the limit: a softer warning, cash orders still come', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false))
        ..cashResult = Success(CashStatus.fromJson(cashJson(level: 'warning')));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.textContaining('close to your cash limit'), findsOneWidget);
      expect(find.textContaining('Cash orders are paused'), findsNothing);
    });

    testWidgets('under the warning, no limit, or no answer: no banner', (tester) async {
      for (final result in <Result<CashStatus>>[
        Success(CashStatus.fromJson(cashJson(level: 'ok'))),
        const Success(CashStatus.empty),
        const Failure(ApiFailure(code: ApiErrorCode.serverError, message: 'No')),
      ]) {
        final repository = FakeDriverRepository()
          ..profileResult = Success(profileFixture(online: false))
          ..cashResult = result;
        final session = buildSession(repository);
        await session.restore();

        await mount(tester, const DriverDashboardScreen(), session: session);
        await tester.pumpAndSettle();

        expect(find.byKey(const Key('hand-in-cash')), findsNothing);
      }
    });
  });

  group('busy areas', () {
    testWidgets('off at first; the button shows the list, nearest first, and hides it again', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false))
        ..demandResult = Success(DemandMap.fromJson(demandJson()));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('busy-areas')), findsNothing);
      expect(repository.calls, isNot(contains('demand')));

      await tester.tap(find.byKey(const Key('demand-toggle')));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('demand'));
      expect(find.text('Busy areas near you'), findsOneWidget);
      expect(find.text('Orders waiting for a driver in the city: 4'), findsOneWidget);
      // Nearest first: the Gombe area, a few hundred metres away.
      final gombe = tester.getTopLeft(find.byKey(const Key('busy-area-87838e328ffffff')));
      final limete = tester.getTopLeft(find.byKey(const Key('busy-area-87838e32cffffff')));
      expect(gombe.dy, lessThan(limete.dy));
      expect(find.text('Very busy'), findsOneWidget);
      expect(find.text('Usually busy at this hour'), findsOneWidget);
      expect(find.byKey(const Key('busy-areas-location-note')), findsNothing);

      await tester.tap(find.byKey(const Key('demand-toggle')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('busy-areas')), findsNothing);
    });

    testWidgets('without location allowed: busiest first, no distances, and how to see the nearest', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture(online: false))
        ..demandResult = Success(DemandMap.fromJson(demandJson()));
      final session = buildSession(
        repository,
        location: FakeLocationService(
          const LocationReading(availability: LocationAvailability.permissionDeniedForever),
          accessState: LocationAccess.deniedForever,
        ),
      );
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('demand-toggle')));
      await tester.pumpAndSettle();

      expect(find.text('Busy areas in your city'), findsOneWidget);
      expect(find.byKey(const Key('busy-areas-location-note')), findsOneWidget);
      expect(find.textContaining(' away'), findsNothing);
    });

    testWidgets('nothing busy, or the map could not be loaded, is said plainly', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture(online: false));
      final session = buildSession(repository);
      await session.restore();

      await mount(tester, const DriverDashboardScreen(), session: session);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('demand-toggle')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('busy-areas-none')), findsOneWidget);

      repository.demandResult = const Failure(ApiFailure(code: ApiErrorCode.serverError, message: 'No'));
      await session.setShowDemand(false);
      await session.setShowDemand(true);
      await tester.pumpAndSettle();
      expect(find.text('Busy areas could not be loaded. Pull down to try again.'), findsOneWidget);
    });

    test('the circles for the map follow the areas, and none when the layer is off', () {
      final areas = demandAreasOnMap(DemandMap.fromJson(demandJson()));

      expect(areas, hasLength(2));
      expect(areas.first.radiusMetres, 1220);
      expect(demandAreasOnMap(null), isEmpty);
    });
  });

  group('next payout', () {
    testWidgets('the earnings screen gives the next statement, the week, and what is still to be paid', (tester) async {
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..earningsResult = Success(
          EarningsSummary.fromJson({
            'period': 'today',
            'total_centimes': 0,
            'delivery_count': 0,
            'entries': <dynamic>[],
            'next_payout': {
              'schedule': 'weekly',
              'next_statement_at': '2026-12-14T02:00:00+00:00',
              'covers_from': '2026-12-07T00:00:00+01:00',
              'covers_to': '2026-12-14T00:00:00+01:00',
              'paid_within_days': 2,
              'waiting': {'number': 'DRV-2026-0001', 'net_minor': 4500000, 'currency': 'CDF', 'period_end': '2026-12-07T23:00:00+00:00'},
            },
          }),
        );
      final session = buildSession(repository);
      await session.restore();
      await session.refreshEarnings();

      await mount(tester, const EarningsScreen(), session: session);
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(
        find.byKey(const Key('earnings-next-payout')),
        200,
        scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first,
      );

      expect(find.textContaining('Next statement:'), findsOneWidget);
      expect(find.textContaining('For the week of'), findsOneWidget);
      expect(find.text('The money is usually sent within 2 days of the statement.'), findsOneWidget);
      expect(find.text('45 000 CDF on statement DRV-2026-0001 is waiting to be paid.'), findsOneWidget);
    });

    testWidgets('an older server: only how pay is sent', (tester) async {
      final repository = FakeDriverRepository()..profileResult = Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();
      await session.refreshEarnings();

      await mount(tester, const EarningsScreen(), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('earnings-next-payout')), findsNothing);
    });
  });
}
