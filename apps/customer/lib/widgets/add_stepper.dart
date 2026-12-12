import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../features/browse/quick_add.dart';
import '../l10n/tr.dart';
import '../models/menu_item.dart';
import '../models/restaurant.dart';
import '../state/cart_controller.dart';
import 'listenable_selector.dart';

/// The "+" on a dish (plan R1): a dish with no choice to make goes into the
/// bag at once, and the button becomes "− 1 +" so the quantity can be
/// changed right there; a dish with choices opens its options sheet.
///
/// Each half is at least 44 points square, the iOS minimum target.
class AddStepper extends StatelessWidget {
  const AddStepper({super.key, required this.item, required this.restaurant});

  final MenuItem item;
  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final cart = CartController.instance;
    return ListenableSelector<int>(
      listenable: cart,
      // Only this dish's count: a change elsewhere in the bag rebuilds
      // nothing here.
      select: () => cart.restaurantId == restaurant.id ? quantityInBag(cart, item.id) : 0,
      builder: (context, quantity, _) => AnimatedSwitcher(
        duration: TastyMotion.durationSm,
        switchInCurve: TastyMotion.standard,
        transitionBuilder: (child, animation) => ScaleTransition(
          scale: animation,
          alignment: Alignment.centerRight,
          child: FadeTransition(opacity: animation, child: child),
        ),
        child: quantity == 0
            ? _AddButton(key: const ValueKey('add'), item: item, restaurant: restaurant)
            : _Stepper(key: const ValueKey('stepper'), item: item, restaurant: restaurant, quantity: quantity),
      ),
    );
  }
}

class _AddButton extends StatelessWidget {
  const _AddButton({super.key, required this.item, required this.restaurant});

  final MenuItem item;
  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      button: true,
      label: tr('Add {dish} to your bag', {'dish': item.name}),
      excludeSemantics: true,
      child: Material(
        key: Key('add-${item.id}'),
        color: scheme.primaryContainer,
        shape: const CircleBorder(),
        elevation: 2,
        shadowColor: scheme.primary.withValues(alpha: 0.4),
        child: InkWell(
          customBorder: const CircleBorder(),
          onTap: () => quickAdd(context, item, restaurant),
          child: SizedBox(
            width: 44,
            height: 44,
            child: Icon(Icons.add, color: scheme.onPrimaryContainer, size: 24),
          ),
        ),
      ),
    );
  }
}

class _Stepper extends StatelessWidget {
  const _Stepper({super.key, required this.item, required this.restaurant, required this.quantity});

  final MenuItem item;
  final Restaurant restaurant;
  final int quantity;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    Widget half(IconData icon, String label, VoidCallback onTap, Key key) => Semantics(
          button: true,
          label: label,
          excludeSemantics: true,
          child: InkWell(
            key: key,
            customBorder: const CircleBorder(),
            onTap: onTap,
            child: SizedBox(width: 44, height: 44, child: Icon(icon, size: 20, color: scheme.onPrimary)),
          ),
        );

    return Material(
      key: Key('stepper-${item.id}'),
      color: scheme.primary,
      borderRadius: TastyRadii.fullRadius,
      elevation: 2,
      shadowColor: scheme.primary.withValues(alpha: 0.4),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          half(
            quantity == 1 ? Icons.delete_outline : Icons.remove,
            tr('One less'),
            () => removeOneFromBag(CartController.instance, item.id),
            Key('less-${item.id}'),
          ),
          AnimatedSwitcher(
            duration: TastyMotion.durationSm,
            transitionBuilder: (child, animation) => ScaleTransition(scale: animation, child: child),
            child: Text(
              '$quantity',
              key: ValueKey(quantity),
              semanticsLabel: tr('{count} in your bag', {'count': quantity}),
              style: text.titleSmall?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w800),
            ),
          ),
          half(Icons.add, tr('One more'), () => addOneMore(context, item, restaurant), Key('more-${item.id}')),
        ],
      ),
    );
  }
}
