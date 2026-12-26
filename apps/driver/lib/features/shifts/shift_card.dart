import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/driver_ops_models.dart';
import '../../l10n/app_localizations.dart';

/// The shift card on the home sheet (fleet partners, docs/fleet/README.md).
///
/// For a fleet partner's driver: the shift going on now, or the next one,
/// and how many more are booked this week. When the fleet sends orders only
/// during booked shifts, the card says so, and says plainly when there is
/// no shift at all. TastyLife's own drivers have no shifts and see nothing.
class ShiftCard extends StatelessWidget {
  const ShiftCard({super.key, required this.schedule, this.now, this.onRequest});

  final DriverShiftSchedule schedule;

  /// Opens "Swap a shift or ask for a day off" (logistics portal redesign).
  final VoidCallback? onRequest;

  /// For tests.
  final DateTime? now;

  /// Whether there is anything to show: a fleet driver with shifts, or one
  /// whose fleet requires them.
  static bool shows(DriverShiftSchedule? schedule) =>
      schedule != null && schedule.fleet != null && (schedule.shifts.isNotEmpty || schedule.required);

  static String _time(DateTime value) {
    final local = value.toLocal();
    return '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }

  String _day(AppLocalizations l, DateTime start, DateTime today) {
    final local = start.toLocal();
    final day = DateTime(local.year, local.month, local.day);
    final days = day.difference(DateTime(today.year, today.month, today.day)).inDays;
    if (days <= 0) return l.shiftToday;
    if (days == 1) return l.shiftTomorrow;
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}';
  }

  @override
  Widget build(BuildContext context) {
    if (!shows(schedule)) return const SizedBox.shrink();
    final fleet = schedule.fleet!;
    final shifts = schedule.shifts;

    final l = AppLocalizations.of(context);
    final today = (now ?? DateTime.now()).toLocal();
    final current = schedule.onShift && shifts.isNotEmpty ? shifts.first : null;
    final next = current == null ? (shifts.isEmpty ? null : shifts.first) : (shifts.length > 1 ? shifts[1] : null);
    final more = shifts.length - (current != null ? 1 : 0) - (next != null ? 1 : 0);

    final String title;
    if (current != null) {
      title = l.shiftOnNow(_time(current.endsAt));
    } else if (next != null) {
      title = l.shiftNext(_day(l, next.startsAt, today), _time(next.startsAt), _time(next.endsAt));
    } else {
      title = l.shiftNoneBooked;
    }
    final warn = schedule.required && current == null;
    final (background, foreground) = warn
        ? (TastyColors.warningContainer, TastyColors.onWarningContainer)
        : (TastyColors.brandOrangeSoft.withValues(alpha: 0.35), TastyColors.brandInk);

    return Semantics(
      container: true,
      child: Container(
        key: const Key('shift-card'),
        width: double.infinity,
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(color: background, borderRadius: TastyRadii.cardRadius),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(current != null ? Icons.timer_outlined : Icons.event_available, color: foreground),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    title,
                    key: const Key('shift-card-title'),
                    style: TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: foreground),
                  ),
                ),
              ],
            ),
            if (current != null && next != null) ...[
              const SizedBox(height: 6),
              Text(
                l.shiftNext(_day(l, next.startsAt, today), _time(next.startsAt), _time(next.endsAt)),
                style: TextStyle(color: foreground),
              ),
            ],
            if (more > 0) ...[
              const SizedBox(height: 4),
              Text(l.shiftMore(more), style: TextStyle(color: foreground)),
            ],
            if (warn) ...[
              const SizedBox(height: 6),
              Text(l.shiftOnlyDuring(fleet), key: const Key('shift-card-required'), style: TextStyle(color: foreground)),
            ],
            if (schedule.pendingRequests.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(l.shiftRequestsWaiting(schedule.pendingRequests.length.toString()), key: const Key('shift-card-waiting'), style: TextStyle(color: foreground, fontWeight: FontWeight.w700)),
            ],
            if (onRequest != null) ...[
              const SizedBox(height: 8),
              TextButton.icon(
                key: const Key('shift-card-request'),
                style: TextButton.styleFrom(padding: EdgeInsets.zero, foregroundColor: foreground),
                icon: const Icon(Icons.swap_horiz),
                label: Text(l.shiftRequestOpen, style: const TextStyle(fontWeight: FontWeight.w800)),
                onPressed: onRequest,
              ),
            ],
          ],
        ),
      ),
    );
  }
}
