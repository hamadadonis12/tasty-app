import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/branch_status.dart';
import '../../l10n/tr.dart';
import 'city_clock.dart';

/// The words for a branch's state (customer app audit, P0 item 1), the same
/// on Home cards, the restaurant page and dish pages.
class BranchStateText {
  const BranchStateText._();

  /// "18:00", on the restaurant city's clock, as the portal shows it
  /// (staging QA P10).
  static String hhmm(DateTime at) => CityClock.hhmm(at);

  static bool _isTomorrow(DateTime at, DateTime now) =>
      BranchStatus.isSameDay(at, now.toLocal().add(const Duration(days: 1)));

  /// "tomorrow", or the date as 02/01, for "Opens {day} at {time}".
  static String dayLabel(DateTime at, {DateTime? now}) =>
      _isTomorrow(at, now ?? DateTime.now()) ? tr('tomorrow') : _day(at);

  static String _day(DateTime at) {
    final local = at.toLocal();
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}';
  }

  /// A short label for a card, a header chip or a button; null when open.
  static String? short(BranchStatus status, {DateTime? now}) {
    final at = status.opensAt;
    final today = now ?? DateTime.now();

    return switch (status.state) {
      BranchState.open => null,
      BranchState.busy => status.extraMinutes != null && status.extraMinutes! > 0
          ? tr('Busy · +{minutes} min', {'minutes': status.extraMinutes})
          : tr('Busy'),
      // Paused for the rest of the day comes back tomorrow (restaurant ops).
      BranchState.paused => at == null
          ? tr('Paused')
          : BranchStatus.isSameDay(at, today)
              ? tr('Paused · back at {time}', {'time': hhmm(at)})
              : _isTomorrow(at, today)
                  ? tr('Paused · back tomorrow at {time}', {'time': hhmm(at)})
                  : tr('Paused · back {day} at {time}', {'day': _day(at), 'time': hhmm(at)}),
      BranchState.closed =>
        at == null ? tr('Closed now') : tr('Closed now · opens at {time}', {'time': hhmm(at)}),
      BranchState.closedToday => at == null
          ? tr('Closed today')
          : _isTomorrow(at, today)
              ? tr('Closed today · opens tomorrow at {time}', {'time': hhmm(at)})
              : tr('Closed today · opens {day} at {time}', {'day': _day(at), 'time': hhmm(at)}),
      BranchState.unavailable => tr('Not taking orders'),
      BranchState.outOfZone => tr('Not delivering to your address'),
    };
  }

  /// A full sentence for the banner on the restaurant page; null when open.
  static String? sentence(BranchStatus status, {DateTime? now}) {
    final at = status.opensAt;
    final today = now ?? DateTime.now();

    return switch (status.state) {
      BranchState.open => null,
      BranchState.busy => status.extraMinutes != null && status.extraMinutes! > 0
          ? tr('Busy right now: orders take about {minutes} min longer. You can still order.',
              {'minutes': status.extraMinutes})
          : tr('Busy right now: orders take longer than usual. You can still order.'),
      BranchState.paused => at == null
          ? tr('Not taking orders right now.')
          : BranchStatus.isSameDay(at, today)
              ? tr('Not taking orders right now. Back at {time}.', {'time': hhmm(at)})
              : _isTomorrow(at, today)
                  ? tr('Not taking orders right now. Back tomorrow at {time}.', {'time': hhmm(at)})
                  : tr('Not taking orders right now. Back {day} at {time}.', {'day': _day(at), 'time': hhmm(at)}),
      BranchState.closed =>
        at == null ? tr('Closed now.') : tr('Closed now. Opens at {time}.', {'time': hhmm(at)}),
      BranchState.closedToday => at == null
          ? tr('Closed for today.')
          : _isTomorrow(at, today)
              ? tr('Closed for today. Opens tomorrow at {time}.', {'time': hhmm(at)})
              : tr('Closed for today. Opens {day} at {time}.', {'day': _day(at), 'time': hhmm(at)}),
      BranchState.unavailable => tr('This restaurant is not taking orders right now.'),
      BranchState.outOfZone =>
        tr('This restaurant does not deliver to your address. Choose another address or another restaurant.'),
    };
  }
}

/// Amber for busy (still orderable), grey for everything that stops an order.
({Color background, Color foreground, IconData icon}) _look(BranchStatus status, ColorScheme scheme) {
  return switch (status.state) {
    BranchState.busy => (
        background: TastyColors.warningContainer,
        foreground: TastyColors.onWarningContainer,
        icon: Icons.hourglass_top_rounded,
      ),
    BranchState.paused => (
        background: scheme.surfaceContainerHighest,
        foreground: scheme.onSurfaceVariant,
        icon: Icons.pause_circle_outline,
      ),
    BranchState.outOfZone => (
        background: scheme.surfaceContainerHighest,
        foreground: scheme.onSurfaceVariant,
        icon: Icons.wrong_location_outlined,
      ),
    _ => (
        background: scheme.surfaceContainerHighest,
        foreground: scheme.onSurfaceVariant,
        icon: Icons.schedule,
      ),
  };
}

/// A small label on a card. Nothing at all when the branch is open.
class BranchStateChip extends StatelessWidget {
  const BranchStateChip({super.key, required this.status});

  final BranchStatus status;

  @override
  Widget build(BuildContext context) {
    final label = BranchStateText.short(status);
    if (label == null) return const SizedBox.shrink();

    final look = _look(status, Theme.of(context).colorScheme);

    return Container(
      key: const Key('branch-state-chip'),
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(color: look.background, borderRadius: TastyRadii.fullRadius),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(look.icon, size: 13, color: look.foreground),
          const SizedBox(width: 4),
          Flexible(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: Theme.of(context).textTheme.labelSmall?.copyWith(
                    color: look.foreground,
                    fontWeight: FontWeight.w700,
                  ),
            ),
          ),
        ],
      ),
    );
  }
}

/// The sentence at the top of the restaurant page. Nothing when open.
class BranchStateBanner extends StatelessWidget {
  const BranchStateBanner({super.key, required this.status});

  final BranchStatus status;

  @override
  Widget build(BuildContext context) {
    final sentence = BranchStateText.sentence(status);
    if (sentence == null) return const SizedBox.shrink();

    final look = _look(status, Theme.of(context).colorScheme);

    return Semantics(
      liveRegion: true,
      child: Container(
        key: const Key('branch-state-banner'),
        width: double.infinity,
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(color: look.background, borderRadius: TastyRadii.cardRadius),
        child: Row(
          children: [
            Icon(look.icon, size: 20, color: look.foreground),
            const SizedBox(width: TastySpacing.stackSm),
            Expanded(
              child: Text(
                sentence,
                style: Theme.of(context).textTheme.bodyMedium?.copyWith(color: look.foreground),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
