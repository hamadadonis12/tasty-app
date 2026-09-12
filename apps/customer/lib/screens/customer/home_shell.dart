import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart';

import '../../state/cart_controller.dart';
import 'account_profile_screen.dart';
import 'immersive_home_screen.dart';
import 'live_order_tracking_screen.dart';
import 'order_history_screen.dart';
import 'smart_search_screen.dart';

/// Four-tab production shell that owns the bottom nav.
///
/// Wraps the existing tab-content screens in an [IndexedStack] so each tab
/// preserves its scroll position and state when the user switches away
/// and back. When an order is in progress, a slim active-order bar sits
/// above the bottom nav so customers can jump back to the tracker from
/// any tab (PRD FR-C-011).
class HomeShell extends StatefulWidget {
  const HomeShell({super.key, this.initialIndex = 0});

  /// Which tab to open on. Lets a deep link (e.g. the lock-screen order
  /// notification) land the customer straight on Orders.
  final int initialIndex;

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  late int _index = widget.initialIndex.clamp(0, _tabs.length - 1);

  static const _tabs = <Widget>[
    ImmersiveHomeScreen(hideBottomNav: true),
    SmartSearchScreen(),
    OrderHistoryScreen(),
    AccountProfileScreen(),
  ];

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      // Let tab content scroll behind the translucent nav so the frosted
      // glass has live content to blur (iOS "Liquid Glass" behaviour).
      extendBody: true,
      body: IndexedStack(index: _index, children: _tabs),
      bottomNavigationBar: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          // Slim active-order bar floats just above the glass tab bar.
          ListenableBuilder(
            listenable: CartController.instance,
            builder: (context, _) {
              final order = CartController.instance.activeOrder;
              if (order == null) return const SizedBox.shrink();
              return _ActiveOrderBar(
                onTap: () {
                  HapticFeedback.mediumImpact();
                  Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const LiveOrderTrackingScreen(),
                    ),
                  );
                },
              );
            },
          ),
          // iOS 26 Liquid Glass bottom navigation — real shader-based glass
          // that blurs and refracts the content scrolling behind it.
          GlassTabBar.bottom(
            selectedIndex: _index,
            onTabSelected: (i) {
              HapticFeedback.selectionClick();
              setState(() => _index = i);
            },
            tabs: const [
              GlassTab(
                icon: Icon(Icons.home_outlined),
                activeIcon: Icon(Icons.home),
                label: 'Home',
              ),
              GlassTab(
                icon: Icon(Icons.explore_outlined),
                activeIcon: Icon(Icons.explore),
                label: 'Discover',
              ),
              GlassTab(
                icon: Icon(Icons.receipt_long_outlined),
                activeIcon: Icon(Icons.receipt_long),
                label: 'Orders',
              ),
              GlassTab(
                icon: Icon(Icons.person_outline),
                activeIcon: Icon(Icons.person),
                label: 'Profile',
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ActiveOrderBar extends StatelessWidget {
  const _ActiveOrderBar({required this.onTap});
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final order = CartController.instance.activeOrder!;
    final stage = CartController.instance.simStage;

    String label = 'Order placed · Tap to track';
    IconData icon = Icons.receipt_long;
    if (stage == 'preparing') {
      label = 'Chef is preparing your order';
      icon = Icons.restaurant_menu;
    } else if (stage == 'outForDelivery') {
      label = '${order.driverName} is on the way';
      icon = Icons.pedal_bike;
    } else if (stage == 'arrived') {
      label = '${order.driverName} has arrived · PIN ${order.verificationPin}';
      icon = Icons.pin_drop;
    }

    return Material(
      color: scheme.primaryContainer,
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
          child: Row(
            children: [
              Icon(icon, color: scheme.onPrimaryContainer, size: 20),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      'ACTIVE ORDER · ${order.orderId}',
                      style: text.labelSmall?.copyWith(
                        color: scheme.onPrimaryContainer.withValues(
                          alpha: 0.75,
                        ),
                        letterSpacing: 1.1,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    Text(
                      label,
                      style: text.titleSmall?.copyWith(
                        color: scheme.onPrimaryContainer,
                        fontWeight: FontWeight.w700,
                      ),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 8),
              Icon(Icons.chevron_right, color: scheme.onPrimaryContainer),
            ],
          ),
        ),
      ),
    );
  }
}
