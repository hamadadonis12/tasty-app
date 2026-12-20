import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../widgets/order_timeline.dart';

/// The order's progress as one line of four icons, like HungerStation:
/// restaurant, kitchen, driver, door. Done parts in the text colour, the
/// step in progress in orange, what is still to come greyed.
class TrackingProgress extends StatelessWidget {
  const TrackingProgress({super.key, required this.order, this.stage});

  final CustomerOrder order;

  /// The delivery's stage from tracking, which can be a little ahead of the
  /// order's status (the driver has it before the status says so).
  final String? stage;

  /// Which of the four steps is in progress: 0 waiting for the restaurant,
  /// 1 in the kitchen, 2 on the way (or ready to collect), 3 arrived.
  static int stepOf(CustomerOrder order, {String? stage}) {
    final rank = OrderTimeline.rankOf(order.status, pickup: order.isPickup);
    if (!order.isPickup && stage != null && const ['pickedUp', 'toCustomer'].contains(stage)) return 2;
    if (!order.isPickup && stage != null && const ['arrived', 'handover'].contains(stage)) return 3;
    return switch (rank) {
      <= 1 => 0,
      2 || 3 => 1,
      4 => order.isPickup ? 2 : 1,
      5 => 2,
      _ => 3,
    };
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final step = stepOf(order, stage: stage);
    final icons = <IconData>[
      Icons.storefront_outlined,
      Icons.soup_kitchen_outlined,
      order.isPickup ? Icons.shopping_bag_outlined : Icons.delivery_dining_outlined,
      order.isPickup ? Icons.check_circle_outline : Icons.location_on_outlined,
    ];
    final labels = [
      tr('Order received'),
      tr('Being prepared'),
      order.isPickup ? tr('Ready to collect') : tr('On the way'),
      order.isPickup ? tr('Collected') : tr('Delivered'),
    ];
    final done = scheme.onSurface;
    final now = scheme.primary;
    final later = scheme.outlineVariant;

    Color iconColor(int i) => i < step ? done : (i == step ? now : later);

    Widget segment(int i) {
      // The line after icon i: full when the next step has started, half
      // while step i is in progress.
      final fill = i < step ? 1.0 : (i == step ? 0.5 : 0.0);
      return Expanded(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 6),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(2),
            child: LinearProgressIndicator(
              value: fill,
              minHeight: 3,
              backgroundColor: later,
              color: i < step ? done : now,
            ),
          ),
        ),
      );
    }

    return Semantics(
      label: tr('Step {current} of {total}: {name}', {'current': step + 1, 'total': 4, 'name': labels[step]}),
      excludeSemantics: true,
      child: Row(
        children: [
          for (var i = 0; i < 4; i++) ...[
            Icon(icons[i], size: i == step ? 24 : 20, color: iconColor(i), key: Key('tracking-progress-$i${i == step ? '-now' : ''}')),
            if (i < 3) segment(i),
          ],
        ],
      ),
    );
  }
}
