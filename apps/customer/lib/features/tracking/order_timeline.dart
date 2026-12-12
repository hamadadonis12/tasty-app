import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';

/// Where a step of the timeline stands.
enum TimelineState { done, current, next }

/// One line of the timeline: a step, its words, and the time it happened
/// when it has.
@immutable
class TimelineStep {
  const TimelineStep({required this.status, required this.label, required this.state, this.at});

  final String status;
  final String label;
  final TimelineState state;

  /// From the server's history; null for a step not reached yet.
  final DateTime? at;
}

/// The order's steps with the time of each (package "After ordering"):
/// "Sent to the restaurant 19:02, Being prepared 19:05, ...".
///
/// Every time shown is one the server recorded (status_history). Steps not
/// reached yet are listed without a time, so the customer sees what comes
/// next; nothing is estimated here.
class OrderTimeline extends StatelessWidget {
  const OrderTimeline({super.key, required this.history, required this.status, this.pickup = false});

  final List<OrderStep> history;

  /// The order's status now.
  final String status;

  /// Collected at the restaurant: no driver steps.
  final bool pickup;

  static const _delivery = ['placed', 'accepted', 'preparing', 'ready', 'picked_up', 'delivered'];
  static const _collect = ['placed', 'accepted', 'preparing', 'ready', 'delivered'];

  static String labelFor(String status, {bool pickup = false}) => switch (status) {
        'scheduled' => tr('Scheduled'),
        'placed' => tr('Sent to the restaurant'),
        'accepted' => tr('Accepted by the restaurant'),
        'preparing' => tr('Being prepared'),
        'ready' => pickup ? tr('Ready to collect') : tr('Ready, waiting for a driver'),
        'dispatched' => tr('A driver is on the way to collect it'),
        'picked_up' => tr('On the way to you'),
        'delivered' => pickup ? tr('Collected') : tr('Delivered'),
        'cancelled' => tr('Cancelled'),
        _ => status,
      };

  /// The lines to show, oldest first: the usual steps, plus any step the
  /// history has that is not one of them (a driver on the way to the
  /// restaurant, a cancellation), in the order they happened.
  static List<TimelineStep> stepsFor(List<OrderStep> history, String status, {bool pickup = false}) {
    final times = <String, DateTime>{for (final step in history) step.status: step.at};
    final usual = pickup ? _collect : _delivery;
    final cancelled = status == 'cancelled' || times.containsKey('cancelled');

    // The usual steps in order, with any extra steps placed where they
    // happened in time.
    final order = <String>[...usual];
    for (final step in history) {
      if (order.contains(step.status)) continue;
      if (step.status == 'cancelled') continue;
      // After the last usual step reached before it.
      var at = 0;
      for (var i = 0; i < order.length; i++) {
        final t = times[order[i]];
        if (t != null && !t.isAfter(step.at)) at = i + 1;
      }
      order.insert(at, step.status);
    }

    // A cancelled order shows what happened and then the cancellation,
    // not the steps it will never reach.
    final shown = cancelled ? [...order.where(times.containsKey), 'cancelled'] : order;

    // The current step: the latest one reached.
    var current = -1;
    for (var i = 0; i < shown.length; i++) {
      if (times.containsKey(shown[i]) || shown[i] == status) current = i;
    }

    return [
      for (var i = 0; i < shown.length; i++)
        TimelineStep(
          status: shown[i],
          label: labelFor(shown[i], pickup: pickup),
          at: times[shown[i]],
          state: i < current
              ? TimelineState.done
              : i == current
                  ? (shown[i] == 'delivered' || shown[i] == 'cancelled' ? TimelineState.done : TimelineState.current)
                  : TimelineState.next,
        ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final steps = stepsFor(history, status, pickup: pickup);
    final localizations = MaterialLocalizations.of(context);

    return Container(
      key: const Key('tracking-timeline'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          for (final (index, step) in steps.indexed)
            Semantics(
              key: Key('timeline-${step.status}'),
              label: step.at == null
                  ? step.label
                  : tr('{step} at {time}', {'step': step.label, 'time': localizations.formatTimeOfDay(TimeOfDay.fromDateTime(step.at!))}),
              excludeSemantics: true,
              child: IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    SizedBox(
                      width: 24,
                      child: Column(
                        children: [
                          Icon(
                            switch (step.state) {
                              TimelineState.done => step.status == 'cancelled' ? Icons.cancel : Icons.check_circle,
                              TimelineState.current => Icons.radio_button_checked,
                              TimelineState.next => Icons.radio_button_unchecked,
                            },
                            size: 18,
                            color: step.state == TimelineState.next
                                ? scheme.outline
                                : step.status == 'cancelled'
                                    ? scheme.error
                                    : scheme.primary,
                          ),
                          if (index < steps.length - 1)
                            Expanded(
                              child: Container(
                                width: 2,
                                color: step.state == TimelineState.next ? scheme.outlineVariant : scheme.primary,
                              ),
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(width: TastySpacing.stackSm),
                    Expanded(
                      child: Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: Text(
                          step.label,
                          style: (step.state == TimelineState.current ? text.titleSmall : text.bodyMedium)?.copyWith(
                            color: step.state == TimelineState.next ? scheme.onSurfaceVariant : null,
                          ),
                        ),
                      ),
                    ),
                    if (step.at != null)
                      Text(
                        localizations.formatTimeOfDay(TimeOfDay.fromDateTime(step.at!)),
                        key: Key('timeline-${step.status}-time'),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                  ],
                ),
              ),
            ),
        ],
      ),
    );
  }
}
