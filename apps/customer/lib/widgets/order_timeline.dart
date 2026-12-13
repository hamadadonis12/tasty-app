import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../domain/models/order_models.dart';
import '../features/orders/order_words.dart';
import '../l10n/tr.dart';
import '../features/catalogue/city_clock.dart';

/// Where a step of the order stands.
enum TimelineStepState { done, current, upcoming, stopped }

/// One step on the order's timeline: its words, where it stands, and when it
/// happened when the API said so.
@immutable
class TimelineStep {
  const TimelineStep({required this.id, required this.label, required this.state, this.at});

  final String id;
  final String label;
  final TimelineStepState state;

  /// When the step was reached, from the order's `status_history` (or its
  /// own placed, delivered and cancelled times). Null when unknown: the step
  /// then shows without a time rather than with a guessed one.
  final DateTime? at;
}

/// The order's steps, top to bottom: placed, accepted, being prepared,
/// ready, on the way, delivered - the same words, in the same order, as the
/// restaurant portal and the admin console (staging report P9, R8;
/// docs/product/status-words.md). A pickup has "Ready to collect" and
/// "Collected" and no "On the way". An order for later starts with "Booked
/// for 12:30". The step the order is on pulses slowly, unless the phone asks
/// for less motion; a cancelled order stops at a "Cancelled" step instead of
/// showing steps it will never reach.
///
/// The same block on tracking and on the receipt. Every step comes from the
/// order's status (and the delivery's stage, which can be a little ahead);
/// nothing moves on a timer.
class OrderTimeline extends StatelessWidget {
  const OrderTimeline({super.key, required this.order, this.stage});

  final CustomerOrder order;

  /// The delivery's stage from tracking (pickedUp, toCustomer, ...), when
  /// there is one: a driver can have the food before the order says so.
  final String? stage;

  static const _onTheWayStages = ['pickedUp', 'toCustomer', 'arrived', 'handover'];

  /// The last step: delivered (or collected).
  static const _last = 6;

  /// How far an order in [status] has come: 0 booked, 1 placed, 2 accepted,
  /// 3 being prepared, 4 ready (a driver may be on the way to the
  /// restaurant), 5 on the way, 6 delivered.
  static int rankOf(String status, {required bool pickup}) => switch (status) {
        'scheduled' => 0,
        'placed' => 1,
        'accepted' => 2,
        'preparing' => 3,
        'ready' || 'dispatched' => 4,
        'picked_up' => pickup ? 4 : 5,
        'delivered' => _last,
        _ => 1,
      };

  /// The steps for [order], worked out from what the server said.
  static List<TimelineStep> stepsFor(CustomerOrder order, {String? stage}) {
    final pickup = order.isPickup;
    final cancelled = order.status == 'cancelled';
    final scheduled = order.scheduledFor != null || order.isScheduled;

    var rank = rankOf(order.status, pickup: pickup);
    if (!cancelled && !pickup && stage != null && _onTheWayStages.contains(stage) && rank < 5) rank = 5;

    // A cancelled order went as far as its history shows, and no further.
    if (cancelled) {
      rank = scheduled ? 0 : 1;
      for (final change in order.statusHistory) {
        if (change.status == 'cancelled') continue;
        final reached = rankOf(change.status, pickup: pickup);
        if (reached > rank) rank = reached;
      }
    }

    final all = <(int, TimelineStep Function(TimelineStepState))>[
      if (scheduled)
        (
          0,
          (s) => TimelineStep(
                id: 'booked',
                label: tr('Booked for {time}', {'time': OrderWords.scheduledWhen(order)}),
                state: s,
              ),
        ),
      (
        1,
        (s) => TimelineStep(
              id: 'received',
              // Mobile money not paid yet: the restaurant has not got it.
              label: order.canPayNow ? tr('Waiting for payment') : tr('Order received'),
              state: s,
              at: order.reachedAt('placed'),
            ),
      ),
      (
        2,
        (s) => TimelineStep(
              id: 'accepted',
              label: tr('Accepted'),
              state: s,
              at: order.reachedAt('accepted'),
            ),
      ),
      (
        3,
        (s) => TimelineStep(
              id: 'preparing',
              label: tr('Being prepared'),
              state: s,
              at: order.reachedAt('preparing'),
            ),
      ),
      (
        4,
        (s) => TimelineStep(
              id: 'ready',
              label: pickup ? tr('Ready to collect') : tr('Ready'),
              state: s,
              at: order.reachedAt('ready'),
            ),
      ),
      if (!pickup)
        (
          5,
          (s) => TimelineStep(
                id: 'on-the-way',
                label: tr('On the way'),
                state: s,
                at: order.reachedAt('picked_up'),
              ),
        ),
      (
        _last,
        (s) => TimelineStep(
              id: 'delivered',
              label: pickup ? tr('Collected') : tr('Delivered'),
              state: s,
              at: order.reachedAt('delivered'),
            ),
      ),
    ];

    if (cancelled) {
      return [
        for (final (r, make) in all)
          if (r <= rank) make(TimelineStepState.done),
        TimelineStep(
          id: 'cancelled',
          label: tr('Cancelled'),
          state: TimelineStepState.stopped,
          at: order.reachedAt('cancelled'),
        ),
      ];
    }

    return [
      for (final (r, make) in all)
        make(
          r < rank || rank == _last
              ? TimelineStepState.done
              : r == rank
                  ? TimelineStepState.current
                  : TimelineStepState.upcoming,
        ),
    ];
  }

  /// On the city's clock, as the restaurant and admin see it (P10).
  static String _time(DateTime at) => CityClock.hhmm(at);

  @override
  Widget build(BuildContext context) {
    final steps = stepsFor(order, stage: stage);

    return Column(
      key: const Key('order-timeline'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (var i = 0; i < steps.length; i++)
          _StepRow(step: steps[i], last: i == steps.length - 1, time: steps[i].at == null ? null : _time(steps[i].at!)),
      ],
    );
  }
}

class _StepRow extends StatelessWidget {
  const _StepRow({required this.step, required this.last, this.time});

  final TimelineStep step;
  final bool last;
  final String? time;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final state = step.state;
    final done = state == TimelineStepState.done;
    final line = done ? scheme.primary : scheme.outlineVariant;

    final stateWords = switch (state) {
      TimelineStepState.done => tr('Done'),
      TimelineStepState.current => tr('Now'),
      TimelineStepState.upcoming => tr('Next'),
      TimelineStepState.stopped => tr('Stopped'),
    };

    return Semantics(
      key: Key('timeline-step-${step.id}'),
      label: [step.label, stateWords, ?time].join(', '),
      excludeSemantics: true,
      child: IntrinsicHeight(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SizedBox(
              width: 24,
              child: Column(
                children: [
                  _Dot(state: state, key: Key('timeline-dot-${step.id}-${state.name}')),
                  if (!last)
                    Expanded(
                      child: Center(child: Container(width: 2, color: line)),
                    ),
                ],
              ),
            ),
            const SizedBox(width: TastySpacing.stackSm),
            Expanded(
              child: Padding(
                padding: EdgeInsets.only(bottom: last ? 0 : TastySpacing.stackMd, top: 1),
                child: Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  spacing: 8,
                  children: [
                    Text(
                      step.label,
                      style: (state == TimelineStepState.current ? text.titleSmall : text.bodyMedium)?.copyWith(
                        color: switch (state) {
                          TimelineStepState.upcoming => scheme.onSurfaceVariant,
                          TimelineStepState.stopped => scheme.error,
                          _ => scheme.onSurface,
                        },
                      ),
                    ),
                    if (time != null)
                      Text(
                        time!,
                        key: Key('timeline-time-${step.id}'),
                        style: text.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                          fontFeatures: const [FontFeature.tabularFigures()],
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The marker beside a step: a tick when done, a slow pulse on the step the
/// order is on (still when the phone asks for less motion), an empty ring for
/// what is to come, and a cross for a cancelled order.
class _Dot extends StatefulWidget {
  const _Dot({super.key, required this.state});

  final TimelineStepState state;

  @override
  State<_Dot> createState() => _DotState();
}

class _DotState extends State<_Dot> with SingleTickerProviderStateMixin {
  /// Two seconds a beat (plan §4.5).
  late final AnimationController _pulse = AnimationController(vsync: this, duration: const Duration(seconds: 2));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _sync();
  }

  @override
  void didUpdateWidget(_Dot oldWidget) {
    super.didUpdateWidget(oldWidget);
    _sync();
  }

  void _sync() {
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    if (widget.state == TimelineStepState.current && !still) {
      if (!_pulse.isAnimating) _pulse.repeat();
    } else {
      _pulse.stop();
      _pulse.value = 0;
    }
  }

  @override
  void dispose() {
    _pulse.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return SizedBox(
      width: 24,
      height: 24,
      child: switch (widget.state) {
        TimelineStepState.done => DecoratedBox(
            decoration: BoxDecoration(color: scheme.primary, shape: BoxShape.circle),
            child: Icon(Icons.check, size: 14, color: scheme.onPrimary),
          ),
        TimelineStepState.stopped => DecoratedBox(
            decoration: BoxDecoration(color: scheme.error, shape: BoxShape.circle),
            child: Icon(Icons.close, size: 14, color: scheme.onError),
          ),
        TimelineStepState.upcoming => Center(
            child: Container(
              width: 14,
              height: 14,
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                border: Border.all(color: scheme.outlineVariant, width: 2),
              ),
            ),
          ),
        TimelineStepState.current => AnimatedBuilder(
            animation: _pulse,
            builder: (context, _) {
              // A ring that grows and fades around a solid centre.
              final t = _pulse.value;
              return Stack(
                alignment: Alignment.center,
                children: [
                  Container(
                    width: 14 + 10 * t,
                    height: 14 + 10 * t,
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      color: scheme.primary.withValues(alpha: 0.35 * (1 - t)),
                    ),
                  ),
                  Container(
                    width: 14,
                    height: 14,
                    decoration: BoxDecoration(shape: BoxShape.circle, color: scheme.primary),
                  ),
                ],
              );
            },
          ),
      },
    );
  }
}
