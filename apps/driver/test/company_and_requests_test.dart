import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/domain/models/driver_ops_models.dart';
import 'package:flutter_test/flutter_test.dart';

/// The delivery company in the driver app (logistics portal redesign): the
/// company named on the profile, cash handed to the company, shift requests
/// and the inbox, read from the server's answers.
void main() {
  test('the profile names the company and says when it paused the driver', () {
    final profile = DriverProfile.fromJson({
      'id': 'd-1',
      'name': 'Christian Ngoy',
      'kyc': {'status': 'approved', 'permits_work': true, 'message': ''},
      'is_online': false,
      'has_active_delivery': false,
      'company': {'name': 'Kin Express', 'phone': '+243810000077', 'paused': true, 'paused_reason': 'No helmet', 'shifts_required': false},
    });

    expect(profile.company?.name, 'Kin Express');
    expect(profile.company?.paused, isTrue);
    expect(profile.company?.pausedReason, 'No helmet');
  });

  test('a TastyLife driver has no company', () {
    final profile = DriverProfile.fromJson({
      'id': 'd-2',
      'name': 'Paul',
      'kyc': {'status': 'approved', 'permits_work': true, 'message': ''},
      'is_online': false,
      'has_active_delivery': false,
      'company': null,
    });

    expect(profile.company, isNull);
  });

  test('cash goes to the company, and the last hand-in is listed', () {
    final cash = CashStatus.fromJson({
      'level': 'warning',
      'currency': 'CDF',
      'held_minor': 2000000,
      'hand_in': {'to': 'company', 'how': 'Bring the cash to Kin Express.', 'company': {'name': 'Kin Express', 'phone': '+243810000077'}},
      'recent_hand_ins': [
        {'to': 'company', 'amount_minor': 3000000, 'currency': 'CDF', 'at': '2026-12-16T10:00:00+00:00'},
      ],
    });

    expect(cash.handInToCompany, isTrue);
    expect(cash.companyName, 'Kin Express');
    expect(cash.recentHandIns.single.amountCentimes, 3000000);
  });

  test('shifts carry their ids and the requests with their answers', () {
    final schedule = DriverShiftSchedule.fromJson({
      'fleet': 'Kin Express',
      'required': false,
      'on_shift': false,
      'shifts': [
        {'id': 's-1', 'starts_at': '2026-12-18T17:00:00Z', 'ends_at': '2026-12-18T21:00:00Z'},
      ],
      'requests': [
        {'id': 'r-1', 'kind': 'swap', 'status': 'pending', 'shift': {'starts_at': '2026-12-18T17:00:00Z', 'ends_at': '2026-12-18T21:00:00Z'}},
        {'id': 'r-2', 'kind': 'day_off', 'status': 'declined', 'day': '2026-12-19', 'decision_note': 'Busy Saturday'},
      ],
    });

    expect(schedule.shifts.single.id, 's-1');
    expect(schedule.pendingRequests.single.id, 'r-1');
    expect(schedule.requests.last.kind, ShiftRequestKind.dayOff);
    expect(schedule.requests.last.decisionNote, 'Busy Saturday');
  });

  test('inbox lines are read as the server words them', () {
    final notice = DriverNotice.fromJson({
      'id': 'n-1',
      'type': 'fleet.shift_request',
      'title': 'Kin Express',
      'body': 'Your shift request was approved.',
      'read': false,
      'created_at': '2026-12-16T10:00:00+00:00',
    });

    expect(notice?.title, 'Kin Express');
    expect(notice?.read, isFalse);
  });
}
