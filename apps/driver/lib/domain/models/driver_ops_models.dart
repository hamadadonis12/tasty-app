/// The cash limit, the demand map and the next payout (enterprise gaps B2).
///
/// Shapes of `GET /driver/cash`, `GET /driver/demand` and `next_payout` on
/// `GET /driver/earnings`. Each reads defensively: a field the server does
/// not send leaves the matching part of the screen out, never made up.
library;

/// Where the driver stands against their city's cash limit.
enum CashLevel {
  /// No limit applies in the driver's city.
  none,

  /// Under the warning amount.
  ok,

  /// Above the warning amount: hand cash in soon.
  warning,

  /// Above the limit: no cash orders until cash is handed in.
  over;

  static CashLevel fromWire(String? value) => switch (value) {
    'ok' => CashLevel.ok,
    'warning' => CashLevel.warning,
    'over' => CashLevel.over,
    _ => CashLevel.none,
  };
}

/// `GET /driver/cash`: the cash the driver holds for TastyLife.
class CashStatus {
  const CashStatus({
    required this.level,
    required this.currency,
    required this.heldCentimes,
    this.limitCentimes,
    this.warningCentimes,
    this.toHandInCentimes = 0,
    this.usedPercent,
    this.cashOrdersPaused = false,
    this.handInNote,
    this.handInHow,
    this.supportPhone,
  });

  final CashLevel level;

  /// The city's currency: [heldCentimes] and the limits are in it.
  final String currency;
  final int heldCentimes;
  final int? limitCentimes;
  final int? warningCentimes;

  /// What to hand in to be back at the warning amount.
  final int toHandInCentimes;

  /// How much of the limit is used, 0 to 100.
  final int? usedPercent;

  /// Over the limit: the server sends no cash orders.
  final bool cashOrdersPaused;

  /// Where and when to hand cash in, as the city's administrators wrote it.
  final String? handInNote;

  /// How a hand-in works, in the app's language (from the server).
  final String? handInHow;
  final String? supportPhone;

  /// Worth a banner on the home screen.
  bool get needsHandIn => level == CashLevel.warning || level == CashLevel.over;

  static const empty = CashStatus(level: CashLevel.none, currency: 'CDF', heldCentimes: 0);

  factory CashStatus.fromJson(Map<String, dynamic> json) {
    final handIn = json['hand_in'] is Map ? (json['hand_in'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final note = handIn['note'] as String?;

    return CashStatus(
      level: CashLevel.fromWire(json['level'] as String?),
      currency: json['currency'] as String? ?? 'CDF',
      heldCentimes: (json['held_minor'] as num?)?.toInt() ?? 0,
      limitCentimes: (json['limit_minor'] as num?)?.toInt(),
      warningCentimes: (json['warning_minor'] as num?)?.toInt(),
      toHandInCentimes: (json['to_hand_in_minor'] as num?)?.toInt() ?? 0,
      usedPercent: (json['used_percent'] as num?)?.toInt(),
      cashOrdersPaused: json['cash_orders_paused'] == true,
      handInNote: note == null || note.trim().isEmpty ? null : note.trim(),
      handInHow: handIn['how'] as String?,
      supportPhone: handIn['support_phone'] as String?,
    );
  }
}

/// One busy neighbourhood on the demand map.
class DemandArea {
  const DemandArea({required this.cell, required this.lat, required this.lng, required this.level, this.busyNow = false});

  /// The hexagon's identifier (H3), for keys.
  final String cell;
  final double lat;
  final double lng;

  /// 1 some orders, 2 busy, 3 very busy - against the busiest area of the city.
  final int level;

  /// Busy now, rather than only usually at this hour.
  final bool busyNow;

  factory DemandArea.fromJson(Map<String, dynamic> json) => DemandArea(
    cell: json['cell'] as String? ?? '',
    lat: (json['lat'] as num?)?.toDouble() ?? 0,
    lng: (json['lng'] as num?)?.toDouble() ?? 0,
    level: ((json['level'] as num?)?.toInt() ?? 1).clamp(1, 3).toInt(),
    busyNow: json['now'] == true,
  );
}

/// `GET /driver/demand`: busy areas of the driver's city, by where orders
/// are collected. The same for every driver of the city: the phone's
/// position is never sent for it.
class DemandMap {
  const DemandMap({
    required this.areas,
    this.radiusMetres = 1200,
    this.refreshSeconds = 180,
    this.waitingOrders,
    this.generatedAt,
  });

  final List<DemandArea> areas;

  /// About one area's size on the map.
  final int radiusMetres;

  /// How often the server works the map out again.
  final int refreshSeconds;

  /// Orders waiting for a driver in the whole city, when measured.
  final int? waitingOrders;
  final DateTime? generatedAt;

  factory DemandMap.fromJson(Map<String, dynamic> json) => DemandMap(
    areas: [
      for (final row in json['cells'] as List<dynamic>? ?? const [])
        if (row is Map) DemandArea.fromJson(row.cast<String, dynamic>()),
    ],
    radiusMetres: (json['radius_m'] as num?)?.toInt() ?? 1200,
    refreshSeconds: (json['refresh_seconds'] as num?)?.toInt() ?? 180,
    waitingOrders: (json['waiting_orders'] as num?)?.toInt(),
    generatedAt: DateTime.tryParse(json['generated_at'] as String? ?? ''),
  );
}

/// `next_payout` on the earnings: when pay is next worked out.
///
/// Statements are made once a week for the week before; an administrator
/// then sends the money. So this is the date of the next statement, the
/// week it covers, how many days the payment usually follows (when
/// operations have said), and any statement still waiting to be paid.
class NextPayout {
  const NextPayout({
    required this.schedule,
    required this.nextStatementAt,
    this.coversFrom,
    this.coversTo,
    this.paidWithinDays,
    this.waiting,
  });

  final String schedule;
  final DateTime nextStatementAt;
  final DateTime? coversFrom;
  final DateTime? coversTo;
  final int? paidWithinDays;
  final WaitingStatement? waiting;

  static NextPayout? fromJson(Object? json) {
    if (json is! Map) return null;
    final map = json.cast<String, dynamic>();
    final next = DateTime.tryParse(map['next_statement_at'] as String? ?? '');
    if (next == null) return null;
    final waiting = map['waiting'];

    return NextPayout(
      schedule: map['schedule'] as String? ?? 'weekly',
      nextStatementAt: next,
      coversFrom: DateTime.tryParse(map['covers_from'] as String? ?? ''),
      coversTo: DateTime.tryParse(map['covers_to'] as String? ?? ''),
      paidWithinDays: (map['paid_within_days'] as num?)?.toInt(),
      waiting: waiting is Map ? WaitingStatement.fromJson(waiting.cast<String, dynamic>()) : null,
    );
  }
}

/// A statement made and not paid yet.
class WaitingStatement {
  const WaitingStatement({required this.number, required this.netCentimes, required this.currency});

  final String number;
  final int netCentimes;
  final String currency;

  factory WaitingStatement.fromJson(Map<String, dynamic> json) => WaitingStatement(
    number: json['number'] as String? ?? '',
    netCentimes: (json['net_minor'] as num?)?.toInt() ?? 0,
    currency: json['currency'] as String? ?? 'CDF',
  );
}

/// One shift a fleet partner booked for the driver.
class DriverShiftSlot {
  const DriverShiftSlot({required this.startsAt, required this.endsAt});

  final DateTime startsAt;
  final DateTime endsAt;
}

/// `GET /driver/shifts`: the shifts the driver's fleet booked, the one going
/// on now and the next seven days. [fleet] is null for a TastyLife driver,
/// who has no shifts.
class DriverShiftSchedule {
  const DriverShiftSchedule({this.fleet, this.required = false, this.onShift = false, this.shifts = const []});

  static const empty = DriverShiftSchedule();

  final String? fleet;

  /// The fleet sends orders only during a booked shift.
  final bool required;
  final bool onShift;
  final List<DriverShiftSlot> shifts;

  factory DriverShiftSchedule.fromJson(Map<String, dynamic> json) {
    final slots = <DriverShiftSlot>[];
    for (final raw in (json['shifts'] as List<dynamic>? ?? const [])) {
      if (raw is! Map<String, dynamic>) continue;
      final start = DateTime.tryParse(raw['starts_at'] as String? ?? '');
      final end = DateTime.tryParse(raw['ends_at'] as String? ?? '');
      if (start == null || end == null) continue;
      slots.add(DriverShiftSlot(startsAt: start, endsAt: end));
    }
    return DriverShiftSchedule(
      fleet: json['fleet'] as String?,
      required: json['required'] == true,
      onShift: json['on_shift'] == true,
      shifts: slots,
    );
  }
}
