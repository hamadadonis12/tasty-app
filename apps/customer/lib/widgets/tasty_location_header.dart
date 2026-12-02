import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../screens/customer/cart_screen.dart';
import '../screens/customer/delivery_address_setup_screen.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';
import 'listenable_selector.dart';
import 'tasty_density.dart';
import '../l10n/tr.dart';

/// Toters-style app header: a tinted bar with the active delivery location on
/// the left and quick access to the cart on the right.
///
/// There is no wallet chip. The API has no wallet, so any balance shown here
/// would be invented money - for a guest and a customer alike.
///
/// Replaces the old home top bar (avatar + wordmark + cart + bell). It pulls
/// the address from [AppState] and the cart count from [CartController], so it
/// stays live across the app. The bar paints behind the status bar (it adds
/// the top inset itself), so hosts should NOT wrap it in a top `SafeArea`.
///
/// Two layouts:
/// * **roomy** — one row: location left, labelled cart right.
/// * **compact** (narrow bar, or a large text scale) — the place name gets a
///   full-width row of its own so it is never abbreviated, with the address
///   and an icon-only cart beneath it.
class TastyLocationHeader extends StatelessWidget {
  const TastyLocationHeader({super.key});

  void _openAddress(BuildContext context) {
    HapticFeedback.selectionClick();
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (routeCtx) => DeliveryAddressSetupScreen(
          onConfirm: () => Navigator.of(routeCtx).pop(),
        ),
      ),
    );
  }

  void _openCart(BuildContext context) {
    HapticFeedback.selectionClick();
    Navigator.of(
      context,
    ).push(MaterialPageRoute(builder: (_) => const CartScreen()));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final topInset = MediaQuery.paddingOf(context).top;
    final isDark = Theme.of(context).brightness == Brightness.dark;
    // Warm cream tint in light mode; an elevated dark surface in dark mode so
    // the (light) text and icons stay readable instead of washing out.
    final headerBg = isDark
        ? scheme.surfaceContainerHigh
        : TastyColors.brandOrangeTint;

    return Container(
      color: headerBg,
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        topInset + TastySpacing.stackSm,
        TastySpacing.marginPage,
        TastySpacing.stackMd,
      ),
      // Sized from the real content width rather than MediaQuery.sizeOf: the
      // layout harness renders screens under a MediaQuery that carries a text
      // scale but no size, and the bar must still bound its actions correctly.
      child: LayoutBuilder(
        builder: (context, constraints) {
          final barWidth = constraints.maxWidth;
          // The builder sits inside the page margins, so add them back before
          // comparing against device-width breakpoints.
          final deviceWidth = barWidth + TastySpacing.marginPage * 2;
          // A 320px screen never has room for a labelled balance beside the
          // place name, at any text scale.
          final compact =
              deviceWidth < 360 || isCompactLayout(context, deviceWidth);
          return compact
              ? _compactLayout(context)
              : _roomyLayout(context, barWidth);
        },
      ),
    );
  }

  Widget _roomyLayout(BuildContext context, double barWidth) {
    return Row(
      crossAxisAlignment: CrossAxisAlignment.center,
      children: [
        Expanded(
          child: _LocationBlock(onTap: () => _openAddress(context)),
        ),
        const SizedBox(width: TastySpacing.stackSm),
        // Bounded so the address ellipsizes before the actions can overflow.
        ConstrainedBox(
          constraints: BoxConstraints(maxWidth: barWidth * 0.5),
          child: _Actions(
            compact: false,
            onCart: () => _openCart(context),
          ),
        ),
      ],
    );
  }

  Widget _compactLayout(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        // The place name owns the full width here, so "Home" stays "Home".
        InkWell(
          borderRadius: TastyRadii.mdRadius,
          onTap: () => _openAddress(context),
          child: const _LocationLabel(),
        ),
        const SizedBox(height: 2),
        Row(
          crossAxisAlignment: CrossAxisAlignment.center,
          children: [
            Expanded(
              child: InkWell(
                borderRadius: TastyRadii.mdRadius,
                onTap: () => _openAddress(context),
                child: const _AddressLine(),
              ),
            ),
            const SizedBox(width: TastySpacing.stackSm),
            _Actions(
              compact: true,
              onCart: () => _openCart(context),
              ),
          ],
        ),
      ],
    );
  }
}

/// Place name + address, stacked — the roomy layout's left-hand block.
class _LocationBlock extends StatelessWidget {
  const _LocationBlock({required this.onTap});
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      borderRadius: TastyRadii.mdRadius,
      onTap: onTap,
      child: const Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [_LocationLabel(), SizedBox(height: 2), _AddressLine()],
      ),
    );
  }
}

class _LocationLabel extends StatelessWidget {
  const _LocationLabel();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableSelector<String>(
      listenable: AppState.instance,
      select: () => AppState.instance.addressLabel,
      builder: (context, label, _) => Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.location_on, color: TastyColors.success, size: 22),
          const SizedBox(width: 4),
          Flexible(
            child: Text(
              label,
              style: text.titleMedium?.copyWith(fontWeight: FontWeight.w800),
              overflow: TextOverflow.ellipsis,
            ),
          ),
          Icon(Icons.keyboard_arrow_down, color: scheme.onSurface, size: 22),
        ],
      ),
    );
  }
}

class _AddressLine extends StatelessWidget {
  const _AddressLine();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableSelector<String>(
      listenable: AppState.instance,
      select: () => AppState.instance.addressLine,
      builder: (context, line, _) => Text(
        line,
        style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        maxLines: 1,
        // The street line is the one place an ellipsis is acceptable: it is
        // secondary, and the full address is on the address screen.
        overflow: TextOverflow.ellipsis,
      ),
    );
  }
}

/// The header's actions: the cart, at least 44x44 and carrying its own
/// semantic label, so the icon-only form loses nothing for a screen-reader
/// user.
class _Actions extends StatelessWidget {
  const _Actions({required this.compact, required this.onCart});

  final bool compact;
  final VoidCallback onCart;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [_CartsButton(showLabel: !compact, onTap: onCart)],
    );
  }
}

class _CartsButton extends StatelessWidget {
  const _CartsButton({required this.onTap, this.showLabel = true});
  final VoidCallback onTap;

  /// The "Cart" caption under the trolley. Dropped in the compact layout.
  final bool showLabel;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final badgeRing = isDark
        ? scheme.surfaceContainerHigh
        : TastyColors.brandOrangeTint;
    return ListenableSelector<int>(
      listenable: CartController.instance,
      select: () => CartController.instance.itemCount,
      builder: (context, count, _) {
        return Semantics(
          button: true,
          label: count > 0
              ? (count == 1 ? tr('Cart, 1 item') : tr('Cart, {count} items', {'count': count}))
              : tr('Cart, empty'),
          child: InkWell(
            borderRadius: TastyRadii.mdRadius,
            onTap: onTap,
            child: ConstrainedBox(
              // Every header action clears the 44x44 minimum target.
              constraints: const BoxConstraints(minWidth: 44, minHeight: 44),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 2),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Stack(
                      clipBehavior: Clip.none,
                      children: [
                        Icon(
                          // A trolley, not a basket.
                          Icons.shopping_cart_outlined,
                          color: scheme.onSurface,
                          size: 26,
                        ),
                        if (count > 0)
                          Positioned(
                            // Sits off the icon's top-right corner so the
                            // trolley shape stays readable behind it.
                            top: -7,
                            right: -10,
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 5,
                                vertical: 1,
                              ),
                              decoration: BoxDecoration(
                                color: TastyColors.brandOrange,
                                borderRadius: TastyRadii.fullRadius,
                                border: Border.all(
                                  color: badgeRing,
                                  width: 1.5,
                                ),
                              ),
                              constraints: const BoxConstraints(
                                minWidth: 16,
                                minHeight: 16,
                              ),
                              child: Text(
                                '$count',
                                textAlign: TextAlign.center,
                                style: text.labelSmall?.copyWith(
                                  color: TastyColors.brandInk,
                                  fontWeight: FontWeight.w800,
                                  fontSize: 9.5,
                                ),
                              ),
                            ),
                          ),
                      ],
                    ),
                    if (showLabel) ...[
                      const SizedBox(height: 2),
                      Text(
                        tr('Cart'),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: text.labelMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }
}
