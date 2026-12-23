import 'package:driver/core/result.dart';
import 'package:driver/domain/models/driver_ops_models.dart';
import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// What GET /driver/shifts answers for a fleet driver.
Map<String, dynamic> shiftsJson({bool required = true, bool onShift = false, List<List<DateTime>> shifts = const []}) => {
  'fleet': 'Kin Express Logistics',
  'required': required,
  'timezone': 'Africa/Kinshasa',
  'on_shift': onShift,
  'shifts': [
    for (final s in shifts) {'id': 'x', 'starts_at': s[0].toUtc().toIso8601String(), 'ends_at': s[1].toUtc().toIso8601String()},
  ],
};

Future<FakeDriverRepository> _dashboard(WidgetTester tester, Map<String, dynamic>? json) async {
  final repository = FakeDriverRepository()
    ..profileResult = Success(profileFixture(online: false))
    ..shiftsResult = Success(json == null ? DriverShiftSchedule.empty : DriverShiftSchedule.fromJson(json));
  final session = buildSession(repository);
  await session.restore();
  await mount(tester, const DriverDashboardScreen(), session: session);
  await tester.pumpAndSettle();
  return repository;
}

String _hm(DateTime d) => '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

void main() {
  test('reading the server: shifts, and a TastyLife driver with none', () {
    final now = DateTime.now();
    final schedule = DriverShiftSchedule.fromJson(shiftsJson(shifts: [[now, now.add(const Duration(hours: 2))]]));
    expect(schedule.fleet, 'Kin Express Logistics');
    expect(schedule.required, isTrue);
    expect(schedule.shifts, hasLength(1));
    expect(DriverShiftSchedule.fromJson({'fleet': null, 'shifts': []}).fleet, isNull);
  });

  testWidgets('on shift: until when, and the next one', (tester) async {
    final now = DateTime.now();
    final end = now.add(const Duration(hours: 2));
    final nextStart = now.add(const Duration(days: 1));
    final nextEnd = nextStart.add(const Duration(hours: 4));
    final repository = await _dashboard(
      tester,
      shiftsJson(onShift: true, shifts: [
        [now.subtract(const Duration(hours: 1)), end],
        [nextStart, nextEnd],
      ]),
    );

    expect(repository.calls, contains('shifts'));
    expect(find.byKey(const Key('shift-card')), findsOneWidget);
    expect(find.text('On shift until ${_hm(end)}'), findsOneWidget);
    expect(find.text('Next shift: tomorrow, ${_hm(nextStart)} – ${_hm(nextEnd)}'), findsOneWidget);
    expect(find.byKey(const Key('shift-card-required')), findsNothing);
  });

  testWidgets('shifts required and none booked: says orders come only during shifts', (tester) async {
    await _dashboard(tester, shiftsJson());

    expect(find.text('No shift booked'), findsOneWidget);
    expect(find.text('Kin Express Logistics sends you orders only during your booked shifts.'), findsOneWidget);
  });

  testWidgets('a TastyLife driver, or a fleet with no shifts and none required: no card', (tester) async {
    await _dashboard(tester, null);
    expect(find.byKey(const Key('shift-card')), findsNothing);

    await _dashboard(tester, shiftsJson(required: false));
    expect(find.byKey(const Key('shift-card')), findsNothing);
  });
}
