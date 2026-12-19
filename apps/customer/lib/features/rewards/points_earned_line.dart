import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';

/// "+120 points" on a delivered order (plan A1): what the server's ledger
/// says this order earned. Nothing while the ledger has no entry for it -
/// points are counted by the server on delivery, never by the app.
class PointsEarnedLine extends StatefulWidget {
  const PointsEarnedLine({super.key, required this.order});

  final CustomerOrder order;

  /// The points the ledger credits to [reference] for a delivery.
  static int earnedFor(String reference) {
    var points = 0;
    for (final entry in CustomerServices.instance.rewards.entries) {
      if (entry.orderReference == reference && entry.reason == 'earned' && entry.points > 0) points += entry.points;
    }
    return points;
  }

  @override
  State<PointsEarnedLine> createState() => _PointsEarnedLineState();
}

class _PointsEarnedLineState extends State<PointsEarnedLine> {
  @override
  void initState() {
    super.initState();
    // Delivery already re-reads the ledger; an order opened later may find
    // it not read yet.
    final rewards = CustomerServices.instance.rewards;
    if (!rewards.isGuest && !rewards.isLoading && rewards.entries.isEmpty) rewards.load();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return ListenableBuilder(
      listenable: CustomerServices.instance.rewards,
      builder: (context, _) {
        final points = PointsEarnedLine.earnedFor(widget.order.reference);
        if (points <= 0) return const SizedBox.shrink();

        return Row(
          key: const Key('points-earned'),
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.stars_rounded, size: 20, color: scheme.onSurface),
            const SizedBox(width: 6),
            Flexible(
              child: Text(
                points == 1 ? tr('+1 point') : tr('+{points} points', {'points': points}),
                style: text.titleSmall?.copyWith(color: scheme.onSurface),
              ),
            ),
          ],
        );
      },
    );
  }
}
