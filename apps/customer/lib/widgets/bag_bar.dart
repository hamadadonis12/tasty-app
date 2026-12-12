import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../screens/customer/cart_screen.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';

/// The bar at the bottom of a restaurant page (plan R2): how many dishes are
/// in the bag and what they come to, one tap from the bag. It appears with
/// the first dish and gives a little bounce each time one is added.
///
/// Under the restaurant's minimum order it says how much more is needed;
/// under the small-order threshold, how much more avoids that fee. Both are
/// worked out from the menu prices on screen, for speed: checkout prices the
/// bag on the server.
class BagBar extends StatefulWidget {
  const BagBar({super.key, required this.restaurant});

  final Restaurant restaurant;

  @override
  State<BagBar> createState() => _BagBarState();
}

class _BagBarState extends State<BagBar> {
  final CartController _cart = CartController.instance;
  late int _count = _cart.itemCount;
  double _scale = 1;

  @override
  void initState() {
    super.initState();
    _cart.addListener(_onCart);
  }

  @override
  void dispose() {
    _cart.removeListener(_onCart);
    super.dispose();
  }

  void _onCart() {
    if (!mounted) return;
    final next = _cart.itemCount;
    final grew = next > _count;
    setState(() {
      _count = next;
      if (grew) _scale = 1.06;
    });
    if (grew) {
      Future<void>.delayed(TastyMotion.durationSm, () {
        if (mounted) setState(() => _scale = 1);
      });
    }
  }

  /// What still stands between the bag and a cheaper or possible order, or
  /// null. Only for this restaurant's bag.
  String? get _hint {
    final r = widget.restaurant;
    if (_cart.restaurantId != r.id || _cart.items.isEmpty) return null;
    final subtotal = (_cart.subtotal * 100).round();
    final minimum = r.minimumOrderCentimes;
    if (minimum != null && minimum > 0 && subtotal < minimum) {
      return tr('Add {amount} more to order', {'amount': formatMoney(minimum - subtotal, r.currency)});
    }
    final threshold = r.smallOrderThresholdCentimes;
    final fee = r.smallOrderFeeCentimes;
    if (threshold != null && fee != null && fee > 0 && subtotal < threshold) {
      return tr('Add {amount} more to avoid the {fee} small-order fee', {
        'amount': formatMoney(threshold - subtotal, r.currency),
        'fee': formatMoney(fee, r.currency),
      });
    }
    return null;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final empty = _count == 0;
    final hint = _hint;

    return AnimatedSwitcher(
      duration: TastyMotion.durationMd,
      switchInCurve: TastyMotion.emphasizedDecelerate,
      transitionBuilder: (child, animation) => SlideTransition(
        position: Tween(begin: const Offset(0, 1.2), end: Offset.zero).animate(animation),
        child: child,
      ),
      child: empty
          ? const SizedBox.shrink(key: ValueKey('bag-bar-empty'))
          : AnimatedScale(
              key: const ValueKey('bag-bar'),
              scale: _scale,
              duration: TastyMotion.durationSm,
              curve: Curves.easeOutBack,
              child: Material(
                color: Colors.transparent,
                child: InkWell(
                  key: const Key('bag-bar'),
                  borderRadius: TastyRadii.xlRadius,
                  onTap: () {
                    HapticFeedback.mediumImpact();
                    Navigator.of(context).push(MaterialPageRoute(builder: (_) => const CartScreen()));
                  },
                  child: Container(
                    padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 12),
                    decoration: BoxDecoration(
                      color: scheme.primary,
                      borderRadius: TastyRadii.xlRadius,
                      boxShadow: TastyShadows.glow,
                    ),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Row(
                          children: [
                            AnimatedSwitcher(
                              duration: TastyMotion.durationSm,
                              transitionBuilder: (c, a) => ScaleTransition(scale: a, child: c),
                              child: Container(
                                key: ValueKey(_count),
                                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                                decoration: BoxDecoration(
                                  color: scheme.onPrimary.withValues(alpha: 0.18),
                                  borderRadius: TastyRadii.fullRadius,
                                ),
                                child: Text(
                                  '$_count',
                                  key: const Key('bag-bar-count'),
                                  style: text.labelLarge?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w800),
                                ),
                              ),
                            ),
                            const SizedBox(width: TastySpacing.stackMd),
                            // The words give way before the total does.
                            Expanded(
                              child: Text(
                                _count == 1 ? tr('View bag · 1 item') : tr('View bag · {count} items', {'count': _count}),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.titleSmall?.copyWith(color: scheme.onPrimary),
                              ),
                            ),
                            const SizedBox(width: TastySpacing.stackSm),
                            Text(
                              formatFc(_cart.subtotal.round()),
                              key: const Key('bag-bar-total'),
                              style: text.titleSmall?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w800),
                            ),
                          ],
                        ),
                        if (hint != null) ...[
                          const SizedBox(height: 4),
                          Text(
                            hint,
                            key: const Key('bag-bar-hint'),
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                            style: text.labelMedium?.copyWith(color: scheme.onPrimary.withValues(alpha: 0.9)),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
            ),
    );
  }
}
