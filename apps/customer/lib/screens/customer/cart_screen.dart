import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'checkout_payment_screen.dart';
import '../../l10n/tr.dart';

/// Cart bag — listing every line in [CartController], stepper to adjust,
/// swipe / icon to remove. Sticky "Checkout · subtotal" CTA at the bottom.
///
/// Empty-state when the cart is empty.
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
                    onPressed: () {
                      HapticFeedback.lightImpact();
                      cart.clear();
                    },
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
            itemCount: cart.items.length,
            separatorBuilder: (_, _) => const SizedBox(height: 10),
            itemBuilder: (_, i) => _LineRow(index: i, item: cart.items[i]),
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
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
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
                    style: text.labelMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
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
              onPressed: () => Navigator.of(context).maybePop(),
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
