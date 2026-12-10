import 'package:flutter/foundation.dart';

/// Where a branch stands right now, as the server decided it (customer app
/// audit, P0 item 1).
///
/// One state, shown the same way on Home cards, the restaurant page and dish
/// pages. Busy is its own state: the kitchen is slower but still takes
/// orders, so it is never shown as closed.
enum BranchState {
  /// Taking orders as usual.
  open,

  /// Taking orders, with a longer wait ([BranchStatus.extraMinutes]).
  busy,

  /// Stopped for a while by the restaurant; back at [BranchStatus.opensAt]
  /// later today, or until further notice when that is null.
  paused,

  /// Outside opening hours; opens later today at [BranchStatus.opensAt].
  closed,

  /// No more opening today; [BranchStatus.opensAt] is the next one, if any.
  closedToday,

  /// The restaurant or branch is switched off.
  unavailable,

  /// It does not deliver to the address the customer chose.
  outOfZone,
}

@immutable
class BranchStatus {
  const BranchStatus(this.state, {this.opensAt, this.extraMinutes});

  static const open = BranchStatus(BranchState.open);

  static const outOfZone = BranchStatus(BranchState.outOfZone);

  /// The API's `state` object: `{code, opens_at, extra_minutes}`.
  ///
  /// When an older API sends no state, it is worked out from what it does
  /// send: is_open, orderable, next_opening_at and the menu's busy flag.
  factory BranchStatus.fromApi(
    Object? state, {
    bool isOpen = true,
    bool orderable = true,
    String? nextOpeningAt,
    bool busy = false,
    int? busyMinutes,
    DateTime? now,
  }) {
    if (state is Map) {
      final code = state['code'];
      final opensAt = DateTime.tryParse(state['opens_at'] as String? ?? '');
      final extra = (state['extra_minutes'] as num?)?.toInt();
      final known = switch (code) {
        'open' => BranchState.open,
        'busy' => BranchState.busy,
        'paused' => BranchState.paused,
        'closed' => BranchState.closed,
        'closed_today' => BranchState.closedToday,
        'unavailable' => BranchState.unavailable,
        _ => null,
      };
      if (known != null) return BranchStatus(known, opensAt: opensAt, extraMinutes: extra);
    }

    return derive(
      isOpen: isOpen,
      orderable: orderable,
      opensAt: DateTime.tryParse(nextOpeningAt ?? ''),
      busy: busy,
      busyMinutes: busyMinutes,
      now: now,
    );
  }

  /// The state from the older yes/no fields.
  static BranchStatus derive({
    required bool isOpen,
    required bool orderable,
    DateTime? opensAt,
    bool busy = false,
    int? busyMinutes,
    DateTime? now,
  }) {
    if (!isOpen) {
      if (opensAt == null) return const BranchStatus(BranchState.closed);
      return BranchStatus(
        isSameDay(opensAt, now ?? DateTime.now()) ? BranchState.closed : BranchState.closedToday,
        opensAt: opensAt,
      );
    }
    if (!orderable) return const BranchStatus(BranchState.unavailable);
    if (busy) return BranchStatus(BranchState.busy, extraMinutes: busyMinutes);
    return open;
  }

  /// The same calendar day on this phone.
  static bool isSameDay(DateTime a, DateTime b) {
    final x = a.toLocal();
    final y = b.toLocal();
    return x.year == y.year && x.month == y.month && x.day == y.day;
  }

  final BranchState state;

  /// When it opens or comes back, when known.
  final DateTime? opensAt;

  /// Busy mode's extra minutes on the wait.
  final int? extraMinutes;

  /// Whether an order can be placed now. Busy counts: it is only slower.
  bool get canOrder => state == BranchState.open || state == BranchState.busy;

  bool get isBusy => state == BranchState.busy;

  @override
  bool operator ==(Object other) =>
      other is BranchStatus && other.state == state && other.opensAt == opensAt && other.extraMinutes == extraMinutes;

  @override
  int get hashCode => Object.hash(state, opensAt, extraMinutes);
}
