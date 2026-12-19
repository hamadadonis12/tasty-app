import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../domain/models/order_models.dart';
import '../features/session/customer_services.dart';
import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../screens/customer/cart_screen.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';

/// "View bag · 3 items · 24 500 FC" at the foot of a menu (HungerStation
/// plan R2). Shown only once something is in the bag; it pops when a dish
/// goes in. Under it, when the restaurant says so, how much more reaches the
/// minimum order, avoids the small-order fee or brings free delivery.
///
/// The total is worked out here from the menu prices, at once, then checked
/// with the server once the customer stops adding for 600 ms.
class BagBar extends StatefulWidget {
  const BagBar({super.key, this.restaurant, this.onOpen});

  /// The restaurant whose menu this is: its thresholds give the hint.
  final Restaurant? restaurant;

  /// Opens the bag. By default, the bag screen.
  final VoidCallback? onOpen;

  /// How long the customer may pause between adds before the server checks
  /// the total.
  static const checkAfter = Duration(milliseconds: 600);

  @override
  State<BagBar> createState() => _BagBarState();
}

class _BagBarState extends State<BagBar> with SingleTickerProviderStateMixin {
  final CartController _cart = CartController.instance;
  late final AnimationController _pop;
  int _count = 0;
  int _added = 0;
  Timer? _debounce;

  /// The server's subtotal, and the bag it was for.
  int? _serverSubtotal;
  String? _serverFor;

  @override
  void initState() {
    super.initState();
    _pop = AnimationController(vsync: this, duration: const Duration(milliseconds: 700));
    _count = _cart.itemCount;
    _cart.addListener(_onCart);
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _cart.removeListener(_onCart);
    _pop.dispose();
    super.dispose();
  }

  /// What the bag is made of, to tell whether a server answer still fits.
  String get _fingerprint => [
        _cart.branchId ?? '',
        for (final l in _cart.items) '${l.comboId ?? l.menuItemId ?? l.id}:${l.quantity}:${([...l.modifierIds]..sort()).join(',')}',
      ].join('|');

  void _onCart() {
    if (!mounted) return;
    final count = _cart.itemCount;
    if (count > _count && !MediaQuery.disableAnimationsOf(context)) {
      _added = count - _count;
      _pop.forward(from: 0);
    }
    _count = count;
    setState(() {});
    _debounce?.cancel();
    if (count > 0) _debounce = Timer(BagBar.checkAfter, _check);
  }

  /// The bag as the server prices it, or null when a line cannot be sent.
  List<CartLineRequest>? _lines() {
    final lines = <CartLineRequest>[];
    for (final l in _cart.items) {
      if (l.isCombo) {
        lines.add(CartLineRequest.combo(comboId: l.comboId!, quantity: l.quantity));
      } else if (l.menuItemId != null && l.menuItemId!.isNotEmpty) {
        lines.add(CartLineRequest(itemId: l.menuItemId!, quantity: l.quantity, modifierIds: l.modifierIds));
      } else {
        return null;
      }
    }
    return lines;
  }

  Future<void> _check() async {
    if (!mounted || _cart.itemCount == 0) return;
    // Only while the menu is on screen: the bag and checkout check their own.
    if (!(ModalRoute.of(context)?.isCurrent ?? true)) return;
    final branchId = _cart.branchId;
    final here = widget.restaurant?.branchId;
    if (branchId == null || (here != null && here != branchId)) return;
    final services = CustomerServices.instance;
    final point = services.session.deliveryPoint;
    final lines = _lines();
    if (point == null || lines == null) return;
    final asked = _fingerprint;
    final result = await services.session.ordering.validateCart(
      branchId: branchId,
      lines: lines,
      addressId: point.addressId,
      lat: point.addressId == null ? point.lat : null,
      lng: point.addressId == null ? point.lng : null,
      clientSubtotalCentimes: _localCentimes,
    );
    if (!mounted || asked != _fingerprint) return;
    final quote = result.valueOrNull;
    if (quote == null) return;
    setState(() {
      _serverSubtotal = quote.subtotalCentimes;
      _serverFor = asked;
    });
  }

  /// The bag priced from the menu, in centimes.
  int get _localCentimes => (_cart.subtotal * 100).round();

  /// The best subtotal known: the server's, when it priced this very bag.
  int get _subtotalCentimes => _serverFor == _fingerprint && _serverSubtotal != null ? _serverSubtotal! : _localCentimes;

  /// How much more the bag needs, and for what, or null.
  String? _hint() {
    final r = widget.restaurant;
    if (r == null) return null;
    final here = r.branchId != null ? _cart.branchId == r.branchId : _cart.restaurantId == r.id;
    if (!here) return null;
    final subtotal = _subtotalCentimes;
    // Under the restaurant's minimum the order cannot be placed at all
    // (close-out), which matters more than any fee.
    final minimum = r.minimumOrderCentimes;
    if (minimum != null && minimum > subtotal) {
      return tr('Add {amount} more to order', {'amount': _money(minimum - subtotal)});
    }
    final small = r.smallOrderThresholdCentimes;
    if (small != null && small > subtotal) {
      return tr('Add {amount} more to avoid the small-order fee', {'amount': _money(small - subtotal)});
    }
    final free = r.freeDeliveryOverCentimes;
    if (free != null && free > subtotal && (r.deliveryFeeCentimes ?? 1) > 0) {
      return tr('Add {amount} more for free delivery', {'amount': _money(free - subtotal)});
    }
    return null;
  }

  /// Whole francs, rounded up: "3 000 FC" more is always enough.
  static String _money(int centimes) => formatFc((centimes / 100).ceil());

  void _open() {
    HapticFeedback.mediumImpact();
    final open = widget.onOpen;
    if (open != null) {
      open();
      return;
    }
    Navigator.of(context).push(MaterialPageRoute(builder: (_) => const CartScreen()));
  }

  @override
  Widget build(BuildContext context) {
    final count = _cart.itemCount;
    if (count == 0) return const SizedBox.shrink(key: Key('bag-bar-empty'));
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final reduceMotion = MediaQuery.disableAnimationsOf(context);
    final total = formatFc((_subtotalCentimes / 100).round());
    final items = count == 1 ? tr('1 item') : tr('{count} items', {'count': count});
    final hint = _hint();

    // Read as one button: "View bag · 3 items, 24 500 FC".
    final bar = MergeSemantics(
      child: Material(
      color: scheme.primary,
      borderRadius: TastyRadii.fullRadius,
      elevation: 0,
      child: InkWell(
        key: const Key('bag-bar'),
        borderRadius: TastyRadii.fullRadius,
        onTap: _open,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 52),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 10),
            child: Row(
              children: [
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                  decoration: BoxDecoration(
                    color: scheme.onPrimary.withValues(alpha: 0.14),
                    borderRadius: TastyRadii.fullRadius,
                  ),
                  child: Text(
                    '$count',
                    key: const Key('bag-bar-count'),
                    style: text.labelLarge?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w800),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    '${tr('View bag')}  ·  $items',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: text.titleSmall?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w700),
                  ),
                ),
                const SizedBox(width: 8),
                // The label gives way first; the total shrinks rather than
                // run off a narrow phone at large text.
                ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 140),
                  child: FittedBox(
                    fit: BoxFit.scaleDown,
                    child: Text(
                      total,
                      key: const Key('bag-bar-total'),
                      style: text.titleSmall?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w800),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
      ),
    );

    return Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (hint != null)
            Container(
              key: const Key('bag-bar-hint'),
              margin: const EdgeInsets.only(bottom: TastySpacing.stackSm),
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
              decoration: BoxDecoration(
                color: scheme.inverseSurface,
                borderRadius: TastyRadii.cardRadius,
              ),
              child: Row(
                children: [
                  Icon(Icons.info_outline, size: 16, color: scheme.onInverseSurface),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(hint, style: text.labelMedium?.copyWith(color: scheme.onInverseSurface)),
                  ),
                ],
              ),
            ),
          Stack(
            clipBehavior: Clip.none,
            children: [
              if (reduceMotion)
                bar
              else
                AnimatedBuilder(
                  animation: _pop,
                  builder: (context, child) {
                    // A quick swell and settle, over the first 200 ms.
                    final t = (_pop.value / 0.3).clamp(0.0, 1.0);
                    final scale = _pop.isAnimating ? 1 + 0.06 * (1 - (2 * t - 1).abs()) : 1.0;
                    return Transform.scale(scale: scale, child: child);
                  },
                  child: bar,
                ),
              if (!reduceMotion)
                Positioned(
                  right: 24,
                  top: -6,
                  child: IgnorePointer(
                    child: AnimatedBuilder(
                      animation: _pop,
                      builder: (context, _) {
                        if (!_pop.isAnimating) return const SizedBox.shrink();
                        final v = _pop.value;
                        return Opacity(
                          opacity: (1 - v).clamp(0.0, 1.0),
                          child: Transform.translate(
                            offset: Offset(0, -28 * v),
                            child: Container(
                              key: const Key('bag-bar-plus'),
                              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                              decoration: BoxDecoration(
                                color: scheme.inverseSurface,
                                borderRadius: TastyRadii.fullRadius,
                              ),
                              child: Text('+$_added', style: text.labelMedium?.copyWith(color: scheme.onInverseSurface, fontWeight: FontWeight.w800)),
                            ),
                          ),
                        );
                      },
                    ),
                  ),
                ),
            ],
          ),
        ],
    );
  }
}
