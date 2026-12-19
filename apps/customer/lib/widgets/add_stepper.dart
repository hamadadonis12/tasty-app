import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../models/menu_item.dart';
import '../models/restaurant.dart';
import '../screens/customer/customize_order_screen.dart';
import '../state/cart_controller.dart';
import 'basket_guard.dart';

/// The "+" on a dish row (HungerStation plan R1).
///
/// A dish with no choice to make goes straight in the bag; the "+" then
/// becomes "− 2 +" with how many are in the bag. A dish with a required
/// choice opens its options sheet instead. 44 px buttons, light haptics,
/// and no motion when the phone asks for less.
class AddStepper extends StatelessWidget {
  const AddStepper({
    super.key,
    required this.item,
    required this.restaurant,
    this.allowScheduling = false,
  });

  final MenuItem item;
  final Restaurant restaurant;

  /// The restaurant is closed and the customer is ordering for later (R7).
  final bool allowScheduling;

  static const double _button = 44;

  /// The bag line for this dish with nothing to choose: required groups with
  /// a single answer are chosen, optional extras are left out.
  static CartItem quickLine(MenuItem item) {
    final ids = <String>[];
    final names = <String>[];
    var price = item.price;
    for (final g in item.modifiers) {
      if (!isOnlyChoice(g)) continue;
      for (final o in g.options) {
        if (o.id != null) ids.add(o.id!);
        names.add(o.name);
        price += o.priceDelta;
      }
    }
    return CartItem(
      id: item.id,
      menuItemId: item.id,
      modifierIds: ids,
      assetKey: item.assetKey,
      name: item.name,
      price: price,
      image: item.image,
      modifier: names.isEmpty ? null : names.join(', '),
      quantity: 1,
    );
  }

  /// Whether the bag is this restaurant's.
  bool _bagIsHere(CartController cart) =>
      cart.restaurantId == null || cart.restaurantId == restaurant.id || (restaurant.branchId != null && cart.branchId == restaurant.branchId);

  /// How many of this dish are in the bag, every option together.
  int countIn(CartController cart) {
    if (!_bagIsHere(cart)) return 0;
    return cart.items.where((l) => l.menuItemId == item.id).fold(0, (sum, l) => sum + l.quantity);
  }

  int _lastLine(CartController cart) => cart.items.lastIndexWhere((l) => l.menuItemId == item.id);

  Future<void> _add(BuildContext context) async {
    final cart = CartController.instance;
    if (needsOptions(item)) {
      await showOptionsSheet(context, item: item, restaurant: restaurant, allowScheduling: allowScheduling);
      return;
    }
    HapticFeedback.lightImpact();
    // One more of what is already in the bag, with its extras.
    final index = _bagIsHere(cart) ? _lastLine(cart) : -1;
    if (index != -1) {
      cart.inc(index);
      return;
    }
    if (!await bindBasketTo(context, restaurant)) return;
    cart.add(quickLine(item));
  }

  void _remove() {
    final cart = CartController.instance;
    final index = _lastLine(cart);
    if (index == -1) return;
    HapticFeedback.selectionClick();
    cart.dec(index);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final reduceMotion = MediaQuery.disableAnimationsOf(context);
    return ListenableBuilder(
      listenable: CartController.instance,
      builder: (context, _) {
        final cart = CartController.instance;
        final count = countIn(cart);
        final full = count >= CartController.maxQuantity;
        // A white button with dark ink over the photo (design benchmark,
        // Dec 2026): orange stays for the main action of a screen.
        final ink = scheme.onSurface;
        Widget round(IconData icon, String label, Key key, VoidCallback? onTap) => Semantics(
              button: true,
              label: label,
              excludeSemantics: true,
              child: Material(
                color: Colors.transparent,
                shape: const CircleBorder(),
                child: InkWell(
                  key: key,
                  customBorder: const CircleBorder(),
                  onTap: onTap,
                  child: SizedBox.square(
                    dimension: _button,
                    child: Icon(icon, size: 22, color: onTap == null ? ink.withValues(alpha: 0.4) : ink),
                  ),
                ),
              ),
            );
        return AnimatedSize(
          key: Key('stepper-${item.id}'),
          duration: reduceMotion ? Duration.zero : TastyMotion.durationSm,
          curve: TastyMotion.standard,
          alignment: Alignment.centerRight,
          child: DecoratedBox(
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.fullRadius,
              border: Border.all(color: scheme.outlineVariant.withValues(alpha: 0.6), width: 0.5),
              boxShadow: TastyShadows.chip,
            ),
            child: count == 0
                ? round(Icons.add, tr('Add {dish}', {'dish': item.name}), Key('add-${item.id}'), () => _add(context))
                : Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      round(count == 1 ? Icons.delete_outline : Icons.remove, tr('One fewer {dish}', {'dish': item.name}), Key('remove-${item.id}'), _remove),
                      ConstrainedBox(
                        constraints: const BoxConstraints(minWidth: 20),
                        child: Semantics(
                          liveRegion: true,
                          label: tr('{count} in your bag', {'count': count}),
                          excludeSemantics: true,
                          child: Text(
                            '$count',
                            key: Key('count-${item.id}'),
                            textAlign: TextAlign.center,
                            style: text.titleSmall?.copyWith(color: ink, fontWeight: FontWeight.w800),
                          ),
                        ),
                      ),
                      round(Icons.add, tr('Add {dish}', {'dish': item.name}), Key('add-${item.id}'), full ? null : () => _add(context)),
                    ],
                  ),
          ),
        );
      },
    );
  }
}
