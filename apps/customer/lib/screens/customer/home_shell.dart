import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart';
import 'package:liquid_glass_widgets/widgets/surfaces/shared/tab_bar_bottom_internal.dart' show kBottomBarGlassDefaults;

import 'account_profile_screen.dart';
import 'immersive_home_screen.dart';
import 'offer_zone_screen.dart';
import '../../features/rewards/rewards_screen.dart';
import '../../l10n/points_format.dart';
import '../../features/orders/active_order_card.dart';
import '../../features/session/customer_services.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../features/orders/order_history_screen.dart';
import '../../domain/models/notification_models.dart';
import '../../features/support/my_cases_screen.dart';
import '../../services/campaign_link.dart';
import '../../services/cases_link.dart';
import '../../services/order_link.dart';
import '../../widgets/shell_insets.dart';
import '../../widgets/update_banner.dart';
import '../../l10n/tr.dart';

/// The five-tab shell that owns the bottom nav: Home, Offer zone, Orders,
/// Points, Profile (TastyLife Plus package). The Points tab's label is the
/// live balance ("1 pt", "10,000 pts", shortened when long); a guest sees
/// "Points", and the Offer zone and Points tabs ask a guest to sign in.
///
/// Wraps the existing tab-content screens in an [IndexedStack] so each tab
/// preserves its scroll position and state when the user switches away
/// and back. While orders are on their way, a floating card for each sits
/// above the bottom nav so customers can jump back to the tracker from any
/// tab (PRD FR-C-011; HungerStation pass).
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

  /// The tabs open before this one since Home, most recent last. Android
  /// Back walks back through them and then to Home (TL-053); on Home it
  /// leaves the app, as Back does in any Android app. It used to leave the
  /// app from every tab.
  final List<int> _visited = [];

  void _selectTab(int i) {
    if (i == _index) return;
    setState(() {
      _visited.remove(i);
      if (i == 0) {
        _visited.clear();
      } else if (_index != 0) {
        _visited.add(_index);
      }
      _index = i;
    });
  }

  void _back() {
    setState(() => _index = _visited.isEmpty ? 0 : _visited.removeLast());
  }

  /// The glass under the tab labels, tinted from the theme (TL-028). Dark
  /// mode kept the package's white tint while the labels turned white, so
  /// they sat white on a light-grey pane over the food photos.
  // Nearly opaque (design benchmark, Dec 2026): a see-through bar turned
  // muddy over food photos and its labels were hard to read; the leaders
  // all use a solid bar.
  static LiquidGlassSettings _barGlass(ColorScheme scheme) => kBottomBarGlassDefaults.copyWith(
    glassColor: scheme.brightness == Brightness.dark
        ? scheme.surfaceContainerHigh.withValues(alpha: 0.98)
        : scheme.surfaceContainerLowest.withValues(alpha: 0.97),
  );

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
      if (mounted) CasesLink.instance.attach(_openCases);
      // Likewise a marketing message's push (close-out, marketing inbox).
      if (mounted) CampaignLinks.instance.attach(_openCampaign);
    });
  }

  @override
  void dispose() {
    OrderLink.instance.detach(_openOrder);
    CasesLink.instance.detach(_openCases);
    CampaignLinks.instance.detach(_openCampaign);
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

  /// My cases, after a tapped push about a support case (plan S2). The
  /// list is read again as it opens, so the change is on it.
  void _openCases(String? caseId) {
    if (!mounted) return;
    Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => const MyCasesScreen()),
    );
  }

  /// Where a tapped marketing push leads.
  Future<void> _openCampaign(CampaignLink link) async {
    if (!mounted) return;
    await openCampaignLink(Navigator.of(context), link, messenger: ScaffoldMessenger.maybeOf(context));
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
    if (onlyWhileActive && session.activeOrders.isEmpty) return;
    await session.refreshActiveOrder();
    if (!onlyWhileActive) await CustomerServices.instance.orders.load();
  }

  static const _tabs = <Widget>[
    ImmersiveHomeScreen(),
    // Discover left the bar: its craving search is a button on Home's
    // search bar, and search itself opens from Home.
    OfferZoneScreen(),
    CustomerOrderHistoryScreen(),
    CustomerRewardsScreen(),
    AccountProfileScreen(),
  ];

  /// The Points tab's label: the balance the server gave, or "Points" for
  /// a guest and before the first answer. Never a made-up zero.
  static String pointsLabel() {
    final services = CustomerServices.instance;
    if (!services.session.isAuthenticated) return tr('Points');
    final points = services.rewards.balance?.points ?? services.session.loyaltyBalance?.points;
    return points == null ? tr('Points') : formatPoints(points, compact: true);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      // Let tab content scroll behind the translucent nav so the frosted
      // glass has live content to blur (iOS "Liquid Glass" behaviour).
      extendBody: true,
      body: PopScope(
        // Back on any tab but Home goes back a tab instead of closing the app.
        canPop: _index == 0,
        onPopInvokedWithResult: (didPop, _) {
          if (!didPop) _back();
        },
        child: IndexedStack(index: _index, children: _tabs),
      ),
      // Measured, so each tab can leave room for what floats over its
      // bottom (staging QA Q4, P11; see ShellBottomInset).
      bottomNavigationBar: MeasureHeight(
        onChange: (h) => ShellBottomInset.measured.value = h,
        child: Column(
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
          // The orders on their way, as a floating card above the glass tab
          // bar (HungerStation pass): one card, or a pager with dots when
          // there are a few. Driven by the backend's orders, not by a
          // locally simulated one: if the server says nothing is on its
          // way, nothing is. The tab content scrolls behind it and the home
          // list leaves room for it (extendBody reports its height).
          ListenableBuilder(
            listenable: CustomerServices.instance.session,
            builder: (context, _) {
              final orders = CustomerServices.instance.session.activeOrders;
              if (orders.isEmpty) return const SizedBox.shrink();
              return SafeArea(
                top: false,
                bottom: false,
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
                  child: ActiveOrdersPager(
                    orders: orders,
                    onOpen: (order) => _openOrder(order.id),
                  ),
                ),
              );
            },
          ),
          // iOS 26 Liquid Glass bottom navigation — real shader-based glass
          // that blurs and refracts the content scrolling behind it.
          ListenableBuilder(
            listenable: Listenable.merge([CustomerServices.instance.session, CustomerServices.instance.rewards]),
            builder: (context, _) => GlassTabBar.bottom(
            selectedIndex: _index,
            onTabSelected: (i) {
              HapticFeedback.selectionClick();
              _selectTab(i);
            },
            // The theme's ink, in both themes (TL-028), as its navigation
            // bar has it: the open tab in full ink, the others muted.
            settings: _barGlass(scheme),
            selectedIconColor: scheme.onSurface,
            selectedLabelColor: scheme.onSurface,
            unselectedIconColor: scheme.onSurfaceVariant,
            unselectedLabelColor: scheme.onSurfaceVariant,
            tabs: [
              GlassTab(
                icon: Icon(Icons.home_outlined),
                activeIcon: Icon(Icons.home),
                label: tr('Home'),
              ),
              GlassTab(
                icon: Icon(Icons.local_offer_outlined),
                activeIcon: Icon(Icons.local_offer),
                label: tr('Offer zone'),
              ),
              GlassTab(
                icon: Icon(Icons.receipt_long_outlined),
                activeIcon: Icon(Icons.receipt_long),
                label: tr('Orders'),
              ),
              GlassTab(
                icon: Icon(Icons.stars_outlined),
                activeIcon: Icon(Icons.stars),
                label: pointsLabel(),
              ),
              GlassTab(
                icon: Icon(Icons.person_outline),
                activeIcon: Icon(Icons.person),
                label: tr('Profile'),
              ),
            ],
          ),
          ),
        ],
      ),
      ),
    );
  }
}
