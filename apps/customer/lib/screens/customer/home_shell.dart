import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart';

import 'account_profile_screen.dart';
import 'immersive_home_screen.dart';
import '../../domain/models/order_models.dart';
import '../../features/session/customer_services.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../features/orders/order_history_screen.dart';
import '../../services/order_link.dart';
import '../../widgets/update_banner.dart';
import 'smart_search_screen.dart';
import '../../l10n/tr.dart';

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

class _HomeShellState extends State<HomeShell> with WidgetsBindingObserver {
  late int _index = widget.initialIndex.clamp(0, _tabs.length - 1);

  /// The active-order bar and the order list follow the server (audit
  /// CA-25): they were read only at launch, sign-in or after ordering, so a
  /// delivered order kept its bar until the app restarted.
  Timer? _activeOrderTimer;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _activeOrderTimer = Timer.periodic(const Duration(seconds: 60), (_) => _refreshOrders(onlyWhileActive: true));
    // A notification tapped while the app was starting opens its order now
    // that there is somewhere to open it (RM-42).
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) OrderLink.instance.attach(_openOrder);
    });
  }

  @override
  void dispose() {
    OrderLink.instance.detach(_openOrder);
    _activeOrderTimer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  /// The tracker for one order, or for the active order when there is no id.
  void _openOrder(String? orderId) {
    if (!mounted) return;
    Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => LiveTrackingScreen(orderId: orderId)),
    );
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _onResumed();
  }

  /// Back in the foreground: a sign-in that had no signal at launch is tried
  /// again, the token kept fresh (RM-41), then the orders read.
  Future<void> _onResumed() async {
    await CustomerServices.instance.session.onAppResumed();
    // Restaurants and open menus read again (customer app audit P0 item 2):
    // a kitchen that opened, paused or got busy while the app was away
    // used to keep its old state until the app restarted.
    unawaited(CustomerServices.instance.catalogue.refreshAll());
    await _refreshOrders();
  }

  Future<void> _refreshOrders({bool onlyWhileActive = false}) async {
    final session = CustomerServices.instance.session;
    if (!session.isAuthenticated) return;
    if (onlyWhileActive && session.activeOrder == null) return;
    await session.refreshActiveOrder();
    if (!onlyWhileActive) await CustomerServices.instance.orders.load();
  }

  static const _tabs = <Widget>[
    ImmersiveHomeScreen(),
    SmartSearchScreen(),
    CustomerOrderHistoryScreen(),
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
          // A newer version is recommended (RM-42); Later puts it away.
          ListenableBuilder(
            listenable: CustomerServices.instance.session,
            builder: (context, _) {
              final session = CustomerServices.instance.session;
              if (!session.updateSuggested) return const SizedBox.shrink();
              return UpdateBanner(session: session);
            },
          ),
          // Slim active-order bar floats just above the glass tab bar.
          //
          // Driven by the backend's active order, not by a locally simulated
          // one: if the server says nothing is on its way, nothing is.
          ListenableBuilder(
            listenable: CustomerServices.instance.session,
            builder: (context, _) {
              final order = CustomerServices.instance.session.activeOrder;
              if (order == null) return const SizedBox.shrink();
              return _ActiveOrderBar(
                order: order,
                onTap: () {
                  HapticFeedback.mediumImpact();
                  Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const LiveTrackingScreen(),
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
            tabs: [
              GlassTab(
                icon: Icon(Icons.home_outlined),
                activeIcon: Icon(Icons.home),
                label: tr('Home'),
              ),
              GlassTab(
                icon: Icon(Icons.explore_outlined),
                activeIcon: Icon(Icons.explore),
                label: tr('Discover'),
              ),
              GlassTab(
                icon: Icon(Icons.receipt_long_outlined),
                activeIcon: Icon(Icons.receipt_long),
                label: tr('Orders'),
              ),
              GlassTab(
                icon: Icon(Icons.person_outline),
                activeIcon: Icon(Icons.person),
                label: tr('Profile'),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ActiveOrderBar extends StatelessWidget {
  const _ActiveOrderBar({required this.order, required this.onTap});

  /// The backend's order. Nothing here is computed on the device - no stage
  /// advanced by a timer, no driver name, and no handover code, which is a
  /// credential and belongs on the tracking screen behind its own request.
  final CustomerOrder order;

  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    final label = switch (order.status) {
      'placed' => order.restaurant == null
          ? tr('Sent to the restaurant')
          : tr('Sent to {name}', {'name': order.restaurant}),
      'accepted' || 'preparing' => tr('Your order is being prepared'),
      'ready' => tr('Ready, waiting for a driver'),
      'dispatched' => tr('A driver is collecting your order'),
      'picked_up' => tr('On the way to you'),
      _ => tr('Tap to follow your order'),
    };

    final icon = switch (order.status) {
      'accepted' || 'preparing' => Icons.restaurant_menu,
      'dispatched' || 'picked_up' => Icons.pedal_bike,
      _ => Icons.receipt_long,
    };

    return Material(
      color: scheme.primaryContainer,
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(
            horizontal: TastySpacing.marginPage,
            vertical: 10,
          ),
          child: Row(
            children: [
              Icon(icon, size: 18, color: scheme.onPrimaryContainer),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: text.labelLarge?.copyWith(color: scheme.onPrimaryContainer),
                ),
              ),
              Text(
                order.reference,
                style: text.labelSmall?.copyWith(color: scheme.onPrimaryContainer),
              ),
              const SizedBox(width: 6),
              Icon(Icons.chevron_right, size: 18, color: scheme.onPrimaryContainer),
            ],
          ),
        ),
      ),
    );
  }
}
