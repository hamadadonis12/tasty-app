import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'checkout_payment_screen.dart';
import 'customize_order_screen.dart';
import '../../l10n/tr.dart';

/// Cart bag — listing every line in [CartController], stepper to adjust,
/// swipe / icon to remove. Sticky "Checkout · subtotal" CTA at the bottom.
///
/// Empty-state when the cart is empty.
///
/// Clear asks first and can be undone; tapping a dish opens its options to
/// change them (TL-051).
Future<void> confirmClearBag(BuildContext context) async {
  final cart = CartController.instance;
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Empty your bag?')),
      content: Text(tr('Everything in your bag is taken out. You can undo this straight after.')),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Keep'))),
        FilledButton(key: const Key('bag-clear-confirm'), onPressed: () => Navigator.pop(ctx, true), child: Text(tr('Empty bag'))),
      ],
    ),
  );
  if (ok != true || !context.mounted) return;

  final before = cart.snapshot();
  HapticFeedback.lightImpact();
  cart.clear();
  ScaffoldMessenger.of(context).showSnackBar(
    SnackBar(
      key: const Key('bag-cleared'),
      content: Text(tr('Your bag is empty')),
      behavior: SnackBarBehavior.floating,
      duration: const Duration(seconds: 6),
      action: SnackBarAction(label: tr('Undo'), onPressed: () => cart.restore(before)),
    ),
  );
}

/// Open a line's dish with its options chosen, to change them (TL-051).
Future<void> editBagLine(BuildContext context, CartItem line) async {
  final cart = CartController.instance;
  final branchId = cart.branchId;
  final messenger = ScaffoldMessenger.of(context);
  if (line.isCombo || branchId == null || line.menuItemId == null) {
    messenger.showSnackBar(SnackBar(content: Text(tr('This item has no options to change.'))));
    return;
  }

  final restaurant = await CustomerServices.instance.catalogue.loadMenu(branchId);
  final item = restaurant?.menu.where((m) => m.id == line.menuItemId).firstOrNull;
  if (!context.mounted) return;
  if (restaurant == null || item == null) {
    messenger.showSnackBar(SnackBar(content: Text(tr('This dish is not on the menu right now.'))));
    return;
  }
  await Navigator.of(context).push(
    MaterialPageRoute(
      builder: (_) => CustomizeOrderScreen(item: item, restaurantName: restaurant.name, restaurant: restaurant, editLine: line),
    ),
  );
}

class CartScreen extends StatelessWidget {
  const CartScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final cart = CartController.instance;

    return Scaffold(
      backgroundColor: scheme.surface,
      // Frosted app bar + checkout bar; content scrolls under both.
      extendBody: true,
      extendBodyBehindAppBar: true,
      appBar: GlassAppBar(
        leading: const BackButton(),
        title: Text(tr('Your bag')),
        actions: [
          ListenableBuilder(
            listenable: cart,
            builder: (_, _) => cart.items.isEmpty
                ? const SizedBox.shrink()
                : TextButton(
                    key: const Key('bag-clear'),
                    onPressed: () => confirmClearBag(context),
                    child: Text(tr('Clear')),
                  ),
          ),
        ],
      ),
      body: ListenableBuilder(
        listenable: cart,
        builder: (_, _) {
          if (cart.items.isEmpty) {
            return _EmptyState();
          }
          return ListView.separated(
            // Clear the frosted app bar (status bar + toolbar) at the top.
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              MediaQuery.of(context).padding.top +
                  kToolbarHeight +
                  TastySpacing.stackMd,
              TastySpacing.marginPage,
              140,
            ),
            // The restaurant first: one bag is one restaurant (TL-051).
            itemCount: cart.items.length + 1,
            separatorBuilder: (_, _) => const SizedBox(height: 10),
            itemBuilder: (_, i) => i == 0
                ? Text(
                    tr('From {restaurant}', {'restaurant': cart.restaurantName ?? tr('This restaurant')}),
                    key: const Key('bag-restaurant'),
                    style: text.titleSmall,
                  )
                : _LineRow(index: i - 1, item: cart.items[i - 1]),
          );
        },
      ),
      bottomNavigationBar: ListenableBuilder(
        listenable: cart,
        builder: (_, _) {
          if (cart.items.isEmpty) return const SizedBox.shrink();
          return GlassBar(
            child: SafeArea(
              top: false,
              child: Padding(
                padding: const EdgeInsets.all(TastySpacing.marginPage),
                child: FilledButton(
                  onPressed: () {
                    HapticFeedback.mediumImpact();
                    Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => const CheckoutPaymentScreen(),
                      ),
                    );
                  },
                  style: FilledButton.styleFrom(
                    backgroundColor: TastyColors.brandInk,
                    foregroundColor: Colors.white,
                    padding: const EdgeInsets.symmetric(vertical: 16),
                  ),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text(
                        tr('Checkout'),
                        style: text.titleSmall?.copyWith(color: Colors.white),
                      ),
                      const SizedBox(width: 8),
                      Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 10,
                          vertical: 3,
                        ),
                        decoration: BoxDecoration(
                          color: TastyColors.brandOrange,
                          borderRadius: TastyRadii.fullRadius,
                        ),
                        child: Text(
                          formatFc(cart.subtotal.round()),
                          style: text.titleSmall?.copyWith(
                            color: TastyColors.brandInk,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}

class _LineRow extends StatelessWidget {
  const _LineRow({required this.index, required this.item});
  final int index;
  final CartItem item;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final cart = CartController.instance;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
      key: Key('bag-line-$index'),
      borderRadius: TastyRadii.xlRadius,
      onTap: () => editBagLine(context, item),
      child: Container(
      decoration: BoxDecoration(
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      padding: const EdgeInsets.all(10),
      child: Row(
        children: [
          ClipRRect(
            borderRadius: TastyRadii.mdRadius,
            child: SizedBox(
              width: 56,
              height: 56,
              child: TastyFoodImage(path: 
                item.image,
                fit: BoxFit.cover,
                errorBuilder: (_, _, _) =>
                    Container(color: scheme.surfaceContainer),
              ),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(item.name, style: text.titleSmall),
                if (item.modifier != null)
                  Text(
                    item.modifier!,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: text.labelMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                if (!item.isCombo)
                  Text(
                    tr('Tap to change'),
                    style: text.labelSmall?.copyWith(color: scheme.primary),
                  ),
                const SizedBox(height: 4),
                Text(
                  formatFc(item.lineTotal.round()),
                  style: text.titleSmall?.copyWith(color: scheme.primary),
                ),
              ],
            ),
          ),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 4),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.fullRadius,
            ),
            child: Row(
              children: [
                IconButton(
                  iconSize: 18,
                  // Keep a 44px target — compact density shrank these to 40.
                  constraints: const BoxConstraints(
                    minWidth: 44,
                    minHeight: 44,
                  ),
                  padding: EdgeInsets.zero,
                  icon: Icon(
                    item.quantity == 1 ? Icons.delete_outline : Icons.remove,
                  ),
                  onPressed: () {
                    HapticFeedback.selectionClick();
                    cart.dec(index);
                  },
                ),
                Text('${item.quantity}', style: text.titleSmall),
                IconButton(
                  iconSize: 18,
                  constraints: const BoxConstraints(
                    minWidth: 44,
                    minHeight: 44,
                  ),
                  padding: EdgeInsets.zero,
                  icon: const Icon(Icons.add),
                  // At the limit the button says why rather than going quiet.
                  tooltip: cart.canIncrease(index)
                      ? null
                      : tr('Up to {max} of one dish per order', {'max': CartController.maxQuantity}),
                  onPressed: cart.canIncrease(index)
                      ? () {
                          HapticFeedback.selectionClick();
                          cart.inc(index);
                        }
                      : null,
                ),
              ],
            ),
          ),
        ],
      ),
      ),
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 96,
              height: 96,
              decoration: BoxDecoration(
                color: TastyColors.brandOrangeTint,
                shape: BoxShape.circle,
              ),
              child: Icon(
                Icons.shopping_bag_outlined,
                size: 44,
                color: TastyColors.brandOrangeDeep,
              ),
            ),
            const SizedBox(height: TastySpacing.stackLg),
            Text(
              tr('Your bag is empty'),
              style: text.headlineSmall,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(
              tr('Browse restaurants and tap a dish to add it here.'),
              style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: TastySpacing.stackLg),
            FilledButton.icon(
              // To the restaurants, not back to the last menu (TL-053).
              onPressed: () => Navigator.of(context).popUntil((route) => route.isFirst),
              icon: const Icon(Icons.explore_outlined),
              label: Text(tr('Browse restaurants')),
              style: FilledButton.styleFrom(
                backgroundColor: TastyColors.brandOrange,
                foregroundColor: TastyColors.brandInk,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
