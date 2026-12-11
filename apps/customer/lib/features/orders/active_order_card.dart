import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../checkout/menu_bridge.dart';
import '../session/customer_services.dart';

/// The orders on their way, floating above the tab bar (HungerStation pass).
///
/// One order: one card. A few at once: a horizontal pager of cards with a
/// dot per order. Everything on a card comes from the server's order: the
/// arrival window only when the server worked one out, "On time" or
/// "Running late" only when it said which.
class ActiveOrdersPager extends StatefulWidget {
  const ActiveOrdersPager({super.key, required this.orders, required this.onOpen});

  /// Newest first, as the session holds them. Never empty.
  final List<CustomerOrder> orders;

  /// Opens the tracking screen for one order.
  final ValueChanged<CustomerOrder> onOpen;

  /// The card's height, the same with or without a window so the pager does
  /// not jump as orders move on; taller with larger text.
  static double cardHeight(BuildContext context) {
    final scale = MediaQuery.textScalerOf(context).scale(16) / 16;
    return 104 + (scale.clamp(1.0, 2.0).toDouble() - 1) * 44;
  }

  @override
  State<ActiveOrdersPager> createState() => _ActiveOrdersPagerState();
}

class _ActiveOrdersPagerState extends State<ActiveOrdersPager> {
  final PageController _pages = PageController(viewportFraction: 1);
  int _page = 0;

  @override
  void didUpdateWidget(ActiveOrdersPager old) {
    super.didUpdateWidget(old);
    // An order that arrived leaves the pager: stay on a page that exists.
    if (_page >= widget.orders.length) {
      _page = widget.orders.isEmpty ? 0 : widget.orders.length - 1;
      if (_pages.hasClients) _pages.jumpToPage(_page);
    }
  }

  @override
  void dispose() {
    _pages.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final orders = widget.orders;
    if (orders.isEmpty) return const SizedBox.shrink();

    if (orders.length == 1) {
      return ActiveOrderCard(order: orders.single, onTap: () => widget.onOpen(orders.single));
    }

    final scheme = Theme.of(context).colorScheme;
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        SizedBox(
          height: ActiveOrdersPager.cardHeight(context) + 12,
          child: PageView.builder(
            key: const Key('active-orders-pager'),
            controller: _pages,
            itemCount: orders.length,
            onPageChanged: (i) {
              HapticFeedback.selectionClick();
              setState(() => _page = i);
            },
            // Room for the card's shadow inside each page.
            itemBuilder: (context, i) => Padding(
              padding: const EdgeInsets.symmetric(vertical: 6),
              child: ActiveOrderCard(order: orders[i], onTap: () => widget.onOpen(orders[i])),
            ),
          ),
        ),
        Semantics(
          label: tr('Order {current} of {count}', {'current': _page + 1, 'count': orders.length}),
          child: Row(
            key: const Key('active-orders-dots'),
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              for (var i = 0; i < orders.length; i++)
                AnimatedContainer(
                  duration: const Duration(milliseconds: 200),
                  margin: const EdgeInsets.symmetric(horizontal: 3),
                  width: i == _page ? 16 : 6,
                  height: 6,
                  decoration: BoxDecoration(
                    color: i == _page ? scheme.primary : scheme.outlineVariant,
                    borderRadius: BorderRadius.circular(3),
                  ),
                ),
            ],
          ),
        ),
        const SizedBox(height: 4),
      ],
    );
  }
}

/// One order on its way, as a floating card: the restaurant's logo, one
/// sentence, the arrival window in bold, an "On time" / "Running late" chip
/// when the server says so, and a three-step progress bar.
class ActiveOrderCard extends StatelessWidget {
  const ActiveOrderCard({super.key, required this.order, required this.onTap});

  final CustomerOrder order;
  final VoidCallback onTap;

  /// The sentence on the card, in the customer's language.
  static String sentence(CustomerOrder order) {
    final restaurant = (order.restaurant ?? '').trim().isEmpty ? tr('The restaurant') : order.restaurant!.trim();
    if (order.awaitingPayment) return tr('Waiting for your payment');
    return switch (order.status) {
      'placed' => tr('Waiting for {restaurant} to accept your order', {'restaurant': restaurant}),
      'accepted' || 'preparing' => tr('{restaurant} is preparing your order', {'restaurant': restaurant}),
      'ready' when order.isPickup => tr('Your order is ready to collect at {restaurant}', {'restaurant': restaurant}),
      'ready' => tr('Your order is ready for its driver'),
      'dispatched' => tr('A driver is collecting your order'),
      'picked_up' => tr('Your order is on the way'),
      _ => tr('Follow your order'),
    };
  }

  /// Which of the three steps the order is on: 0 accepted/preparing, 1 on
  /// the way (for a pickup: ready to collect), 2 delivered.
  static int step(CustomerOrder order) => switch (order.status) {
        'delivered' => 2,
        'dispatched' || 'picked_up' => 1,
        'ready' when order.isPickup => 1,
        _ => 0,
      };

  static String _time(DateTime at) {
    final local = at.toLocal();
    return '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }

  /// "11:45 – 12:00", or null without a window from the server.
  static String? window(CustomerOrder order) {
    final arrival = order.arrival;
    if (arrival == null) return null;
    return '${_time(arrival.from)} – ${_time(arrival.to)}';
  }

  /// The bundled logo for this order's restaurant, or null.
  static String? logoAsset(CustomerOrder order) {
    final slug = order.restaurantSlug;
    if (slug != null && slug.isNotEmpty) {
      final asset = TastyLogoAssets.logoForRestaurant(MenuBridge.localIdFor(slug));
      if (asset != null) return asset;
    }
    final branchId = order.branchId;
    if (branchId == null) return null;
    return CustomerServices.instance.catalogue.byBranchId(branchId)?.logoAsset;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final text = theme.textTheme;
    final dark = theme.brightness == Brightness.dark;
    final arrival = order.arrival;
    final windowText = window(order);
    final line = sentence(order);
    final restaurant = (order.restaurant ?? '').trim();
    final onTime = arrival?.isOnTime ?? false;
    final late = arrival?.isLate ?? false;

    return Semantics(
      button: true,
      label: [
        line,
        if (arrival != null)
          tr('Arriving between {from} and {to}', {'from': _time(arrival.from), 'to': _time(arrival.to)}),
        if (onTime) tr('On time'),
        if (late) tr('Running late'),
      ].join('. '),
      excludeSemantics: true,
      onTap: onTap,
      child: Container(
        key: Key('active-order-card-${order.id}'),
        height: ActiveOrdersPager.cardHeight(context),
        decoration: BoxDecoration(
          color: dark ? scheme.surfaceContainerHigh : Colors.white,
          borderRadius: BorderRadius.circular(16),
          boxShadow: [
            BoxShadow(
              color: Colors.black.withValues(alpha: dark ? 0.4 : 0.12),
              blurRadius: 16,
              offset: const Offset(0, 4),
            ),
          ],
        ),
        child: Material(
          type: MaterialType.transparency,
          child: InkWell(
            borderRadius: BorderRadius.circular(16),
            onTap: () {
              HapticFeedback.mediumImpact();
              onTap();
            },
            child: Padding(
              padding: const EdgeInsets.fromLTRB(12, 12, 8, 12),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Expanded(
                    child: Row(
                      children: [
                        _Logo(asset: logoAsset(order), name: restaurant),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                line,
                                key: const Key('active-order-sentence'),
                                maxLines: windowText == null ? 2 : 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.bodyMedium?.copyWith(color: scheme.onSurface),
                              ),
                              if (windowText != null) ...[
                                const SizedBox(height: 2),
                                Row(
                                  children: [
                                    Flexible(
                                      child: Text(
                                        windowText,
                                        key: const Key('active-order-window'),
                                        maxLines: 1,
                                        style: text.titleMedium?.copyWith(
                                          fontWeight: FontWeight.w800,
                                          color: scheme.onSurface,
                                          fontFeatures: const [FontFeature.tabularFigures()],
                                        ),
                                      ),
                                    ),
                                    if (onTime || late) ...[
                                      const SizedBox(width: 8),
                                      _TimeChip(late: late),
                                    ],
                                  ],
                                ),
                              ],
                            ],
                          ),
                        ),
                        Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
                      ],
                    ),
                  ),
                  const SizedBox(height: 10),
                  Padding(
                    padding: const EdgeInsets.only(right: 4),
                    child: OrderStepsBar(step: step(order)),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Three segments - accepted/preparing, on the way, delivered - with the
/// current one moving. Steps already done are full; steps to come are empty.
class OrderStepsBar extends StatelessWidget {
  const OrderStepsBar({super.key, required this.step});

  /// 0, 1 or 2.
  final int step;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    // Reduced motion: the current step is drawn half full instead of moving.
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    return Row(
      key: Key('order-steps-$step'),
      children: [
        for (var i = 0; i < 3; i++) ...[
          if (i > 0) const SizedBox(width: 4),
          Expanded(
            child: ClipRRect(
              borderRadius: BorderRadius.circular(2),
              child: SizedBox(
                height: 4,
                child: i < step || step == 2
                    ? ColoredBox(color: scheme.primary)
                    : i == step
                        ? LinearProgressIndicator(
                            key: const Key('order-steps-current'),
                            value: still ? 0.5 : null,
                            minHeight: 4,
                            color: scheme.primary,
                            backgroundColor: scheme.primary.withValues(alpha: 0.18),
                          )
                        : ColoredBox(color: scheme.outlineVariant.withValues(alpha: 0.6)),
              ),
            ),
          ),
        ],
      ],
    );
  }
}

class _TimeChip extends StatelessWidget {
  const _TimeChip({required this.late});

  final bool late;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    // Green for on time, the error colour for late, readable in dark mode.
    final dark = Theme.of(context).brightness == Brightness.dark;
    final onTimeBg = dark ? const Color(0xFF1E4D2B) : const Color(0xFFE3F4E8);
    final onTimeFg = dark ? const Color(0xFFA6E3B5) : const Color(0xFF1B6B34);
    return Container(
      key: Key(late ? 'active-order-late' : 'active-order-on-time'),
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(
        color: late ? scheme.errorContainer : onTimeBg,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        late ? tr('Running late') : tr('On time'),
        style: text.labelSmall?.copyWith(
          color: late ? scheme.onErrorContainer : onTimeFg,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

class _Logo extends StatelessWidget {
  const _Logo({required this.asset, required this.name});

  final String? asset;
  final String name;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final initial = Container(
      width: 44,
      height: 44,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: BorderRadius.circular(12),
      ),
      child: name.isEmpty
          ? Icon(Icons.storefront, color: scheme.onPrimaryContainer, size: 22)
          : Text(
              name.characters.first.toUpperCase(),
              style: Theme.of(context).textTheme.titleMedium?.copyWith(
                    color: scheme.onPrimaryContainer,
                    fontWeight: FontWeight.w800,
                  ),
            ),
    );
    final logo = asset;
    if (logo == null) return initial;
    return BrandLogo(
      asset: logo,
      size: 44,
      semanticLabel: tr('{restaurantName} logo', {'restaurantName': name}),
      borderRadius: BorderRadius.circular(12),
      fallback: initial,
    );
  }
}
