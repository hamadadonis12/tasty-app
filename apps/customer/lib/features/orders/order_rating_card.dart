import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/after_order_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';
import 'rate_order_screen.dart';

/// Rating a delivered order from its page (audit G-111; package "After
/// ordering"): "Rate your order" opens the one screen for the food, the
/// driver and a tip ([RateOrderScreen]); once rated, the score and a thank
/// you. The backend decides whether it can still be rated.
class OrderRatingCard extends StatefulWidget {
  const OrderRatingCard({super.key, required this.order, this.onChanged});

  final CustomerOrder order;

  /// After the rating screen closed having sent something (a tip changes
  /// the order).
  final VoidCallback? onChanged;

  @override
  State<OrderRatingCard> createState() => _OrderRatingCardState();
}

class _OrderRatingCardState extends State<OrderRatingCard> {
  RatingScreen? _screen;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final repo = CustomerServices.instance.afterOrder;
    if (repo == null) return;

    final result = await repo.ratingScreen(widget.order.id);
    if (!mounted) return;

    setState(() => _screen = result.valueOrNull);
  }

  Future<void> _open() async {
    final sent = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => RateOrderScreen(order: widget.order, screen: _screen)),
    );
    if (sent == true) {
      widget.onChanged?.call();
      await _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    final screen = _screen;
    if (screen == null || (!screen.rateable && !screen.rated)) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    if (screen.rated) {
      return Padding(
        key: const Key('order-rated'),
        padding: const EdgeInsets.only(top: TastySpacing.gutterCard),
        child: Text(
          tr('You rated this order {score} out of 5. Thank you.', {'score': screen.restaurantScore}),
          style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        ),
      );
    }

    return Padding(
      key: const Key('order-rating'),
      padding: const EdgeInsets.only(top: TastySpacing.gutterCard),
      child: FilledButton.tonalIcon(
        key: const Key('order-rate-open'),
        icon: const Icon(Icons.star_outline),
        label: Text(tr('Rate your order')),
        onPressed: _open,
      ),
    );
  }
}
