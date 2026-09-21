import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../screens/customer/cart_screen.dart';
import '../screens/customer/delivery_address_setup_screen.dart';
import '../screens/customer/wallet_payments_screen.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';

/// Toters-style app header: a tinted bar with the active delivery location on
/// the left and quick access to the cart and wallet on the right.
///
/// Replaces the old home top bar (avatar + wordmark + cart + bell). It pulls
/// the address from [AppState] and the cart count from [CartController], so it
/// stays live across the app. The bar paints behind the status bar (it adds
/// the top inset itself), so hosts should NOT wrap it in a top `SafeArea`.
class TastyLocationHeader extends StatelessWidget {
  const TastyLocationHeader({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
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
          return Row(
        crossAxisAlignment: CrossAxisAlignment.center,
        children: [
          // ── Location selector ──
          Expanded(
            child: ListenableBuilder(
              listenable: AppState.instance,
              builder: (context, _) {
                final s = AppState.instance;
                return InkWell(
                  borderRadius: TastyRadii.mdRadius,
                  onTap: () {
                    HapticFeedback.selectionClick();
                    Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (routeCtx) => DeliveryAddressSetupScreen(
                          onConfirm: () => Navigator.of(routeCtx).pop(),
                        ),
                      ),
                    );
                  },
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          const Icon(
                            Icons.location_on,
                            color: TastyColors.success,
                            size: 22,
                          ),
                          const SizedBox(width: 4),
                          Flexible(
                            child: Text(
                              s.addressLabel,
                              style: text.titleMedium?.copyWith(
                                fontWeight: FontWeight.w800,
                              ),
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                          Icon(
                            Icons.keyboard_arrow_down,
                            color: scheme.onSurface,
                            size: 22,
                          ),
                        ],
                      ),
                      const SizedBox(height: 2),
                      Text(
                        s.addressLine,
                        style: text.bodyMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ],
                  ),
                );
              },
            ),
          ),
          const SizedBox(width: TastySpacing.stackSm),
          // ── Actions: cart, then wallet ──
          // A compact group pinned to the far right and centred against the
          // location block.
          //
          // Two bounds keep it honest at 320px / 2.0x: the caption text scale
          // is capped (the icons and the 44px targets are not), and the group
          // may never take more than half the bar. The address ellipsizes to
          // make room instead. The old FittedBox scaled the whole group down,
          // which shrank the touch targets below 44px.
          ConstrainedBox(
            constraints: BoxConstraints(maxWidth: barWidth * 0.5),
            child: MediaQuery.withClampedTextScaling(
              maxScaleFactor: 1.15,
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  _CartsButton(
                    // On a narrow bar the caption is dropped; the trolley icon
                    // and its semantic label still say what it is.
                    showLabel: barWidth >= 320,
                    onTap: () {
                      HapticFeedback.selectionClick();
                      Navigator.of(context).push(
                        MaterialPageRoute(builder: (_) => const CartScreen()),
                      );
                    },
                  ),
                  const SizedBox(width: TastySpacing.stackSm),
                  // ── Wallet / points pill ──
                  Flexible(
                    child: _WalletPill(
                      onTap: () {
                        HapticFeedback.selectionClick();
                        Navigator.of(context).push(
                          MaterialPageRoute(
                            builder: (_) => const WalletPaymentsScreen(),
                          ),
                        );
                      },
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
          );
        },
      ),
    );
  }
}

class _CartsButton extends StatelessWidget {
  const _CartsButton({required this.onTap, this.showLabel = true});
  final VoidCallback onTap;

  /// The "Cart" caption under the trolley. Dropped on narrow screens.
  final bool showLabel;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final badgeRing = isDark
        ? scheme.surfaceContainerHigh
        : TastyColors.brandOrangeTint;
    return ListenableBuilder(
      listenable: CartController.instance,
      builder: (context, _) {
        final count = CartController.instance.itemCount;
        return Semantics(
          button: true,
          label: count > 0
              ? 'Cart, $count item${count == 1 ? '' : 's'}'
              : 'Cart, empty',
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
                            border: Border.all(color: badgeRing, width: 1.5),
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
                        'Cart',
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

class _WalletPill extends StatelessWidget {
  const _WalletPill({required this.onTap});
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableBuilder(
      listenable: AppState.instance,
      builder: (context, _) {
        final balance = AppState.instance.balanceFc;
        return Semantics(
          button: true,
          label: 'Wallet and points, balance ${formatFc(balance)}',
          child: Material(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.lgRadius,
            child: InkWell(
              borderRadius: TastyRadii.lgRadius,
              onTap: onTap,
              child: ConstrainedBox(
                constraints: const BoxConstraints(minWidth: 44, minHeight: 44),
                child: Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 10,
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      // Last-resort guard: the balance shrinks before the bar
                      // can overflow. The wallet icon keeps its size.
                      Flexible(
                        child: Text(
                          _compactFc(balance),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: text.titleSmall?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      const SizedBox(width: 6),
                      Icon(
                        Icons.account_balance_wallet_outlined,
                        color: scheme.onSurface,
                        size: 20,
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        );
      },
    );
  }

  /// Compact Franc balance for the pill: `45 800` → `45.8k`, `1 200 000` → `1.2M`.
  static String _compactFc(int fc) {
    if (fc >= 1000000) {
      return '${(fc / 1000000).toStringAsFixed(fc % 1000000 == 0 ? 0 : 1)}M';
    }
    if (fc >= 1000) {
      return '${(fc / 1000).toStringAsFixed(fc % 1000 == 0 ? 0 : 1)}k';
    }
    return '$fc';
  }
}
