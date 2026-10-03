import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/order_feedback_sheet.dart';
import '../../widgets/tasty_density.dart';
import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import '../../services/receipt_pdf.dart';
import '../../state/cart_controller.dart';
import '../../screens/customer/cart_screen.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../screens/customer/order_details_screen.dart';

/// The simulated order history, kept for the component gallery.
///
/// This screen shipped three seeded past orders that every install displayed
/// as though they belonged to whoever was holding the phone, and it read its
/// live order from a device-side simulation. Both are the backend's now; a
/// customer never reaches this file.
///
/// See lib/features/orders/order_history_screen.dart for the real one.
/// `order_history_reorder` — past orders grouped by status with one-tap
/// reorder. Top tabs (Completed / Cancelled / Drafts), cards with
/// restaurant header + items + total + big Reorder CTA.
class OrderHistoryScreen extends StatefulWidget {
  const OrderHistoryScreen({super.key});

  @override
  State<OrderHistoryScreen> createState() => _OrderHistoryScreenState();
}

class _OrderHistoryScreenState extends State<OrderHistoryScreen>
    with SingleTickerProviderStateMixin {
  late final TabController _tab;

  @override
  void initState() {
    super.initState();
    // The tab bar used to be decorative — a TabBar with no TabBarView, so the
    // same completed orders showed under every tab. Drive the body off the
    // controller instead.
    _tab = TabController(length: 3, vsync: this)
      ..addListener(() {
        if (!_tab.indexIsChanging) setState(() {});
      });
  }

  @override
  void dispose() {
    _tab.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        // Left to Flutter's own rule: this screen is both the Orders *tab*
        // inside HomeShell (root route, nothing to go back to) and a pushed
        // route from Account -> Order History. Forcing it off stranded the
        // pushed copy with no way back.
        title: Text(
          'TASTYLIFE',
          style: text.titleLarge?.copyWith(
            color: scheme.primary,
            letterSpacing: 1.4,
          ),
        ),
        centerTitle: true,
        actions: const [
          Padding(
            padding: EdgeInsets.only(right: 12),
            child: CircleAvatar(
              radius: 16,
              backgroundImage: NetworkImage(
                'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=120&q=80',
              ),
            ),
          ),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text('Order History', style: text.headlineSmall),
          const SizedBox(height: 4),
          Text(
            'Review your past culinary journeys and quickly reorder your favorites.',
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackLg),
          // Pill tabs
          Container(
            padding: const EdgeInsets.all(4),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.fullRadius,
            ),
            child: TabBar(
              controller: _tab,
              indicatorSize: TabBarIndicatorSize.tab,
              indicatorPadding: EdgeInsets.zero,
              dividerColor: Colors.transparent,
              splashFactory: NoSplash.splashFactory,
              indicator: const BoxDecoration(
                color: Colors.black,
                borderRadius: TastyRadii.fullRadius,
              ),
              labelColor: Colors.white,
              unselectedLabelColor: scheme.onSurface,
              tabs: const [
                Tab(text: 'Completed'),
                Tab(text: 'Cancelled'),
                Tab(text: 'Drafts'),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.stackLg),
          // Live active order tracking card (interactive navigation link)
          ListenableBuilder(
            listenable: CartController.instance,
            builder: (context, _) {
              final order = CartController.instance.activeOrder;
              // Live tracking only belongs under Completed.
              if (order == null || _tab.index != 0) {
                return const SizedBox.shrink();
              }

              final progress = CartController.instance.simProgress;
              final stageStr = CartController.instance.simStage;

              String stageLabel = 'Preparing Order';
              IconData stageIcon = Icons.restaurant_menu;
              double barVal = 0.35;

              if (stageStr == 'placed') {
                stageLabel = 'Order Placed';
                stageIcon = Icons.receipt_long;
                barVal = 0.15;
              } else if (stageStr == 'preparing') {
                stageLabel = 'Preparing Food';
                stageIcon = Icons.restaurant;
                barVal = 0.40;
              } else if (stageStr == 'outForDelivery') {
                stageLabel = 'Rider is on the Way!';
                stageIcon = Icons.pedal_bike;
                barVal = 0.4 + 0.5 * ((progress - 0.35) / 0.55);
              } else if (stageStr == 'arrived') {
                stageLabel = 'Driver Outside!';
                stageIcon = Icons.pin_drop;
                barVal = 1.0;
              }

              return Container(
                margin: const EdgeInsets.only(bottom: TastySpacing.gutterCard),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: scheme.primaryContainer.withValues(alpha: 0.15),
                  borderRadius: TastyRadii.xlRadius,
                  border: Border.all(
                    color: scheme.primary.withValues(alpha: 0.35),
                    width: 1.5,
                  ),
                  boxShadow: TastyShadows.ambient,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Container(
                          width: 38,
                          height: 38,
                          decoration: BoxDecoration(
                            color: scheme.primary.withValues(alpha: 0.12),
                            shape: BoxShape.circle,
                          ),
                          child: Icon(
                            stageIcon,
                            color: scheme.primary,
                            size: 18,
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                'ACTIVE ORDER IN PROGRESS',
                                style: text.labelSmall?.copyWith(
                                  color: scheme.primary,
                                  fontWeight: FontWeight.bold,
                                  letterSpacing: 1.2,
                                ),
                              ),
                              const SizedBox(height: 2),
                              Text(
                                order.restaurantName,
                                style: text.titleSmall?.copyWith(
                                  fontWeight: FontWeight.bold,
                                ),
                              ),
                            ],
                          ),
                        ),
                        Container(
                          padding: const EdgeInsets.symmetric(
                            horizontal: 10,
                            vertical: 4,
                          ),
                          decoration: BoxDecoration(
                            color: stageStr == 'arrived'
                                ? TastyColors.successContainer
                                : scheme.primaryContainer,
                            borderRadius: TastyRadii.fullRadius,
                          ),
                          child: Text(
                            stageLabel,
                            style: text.labelSmall?.copyWith(
                              color: stageStr == 'arrived'
                                  ? TastyColors.onSuccessContainer
                                  : scheme.onPrimaryContainer,
                              fontWeight: FontWeight.bold,
                            ),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    ClipRRect(
                      borderRadius: TastyRadii.fullRadius,
                      child: LinearProgressIndicator(
                        value: barVal.clamp(0.0, 1.0),
                        minHeight: 5,
                        backgroundColor: scheme.surfaceContainer,
                        valueColor: AlwaysStoppedAnimation(scheme.primary),
                      ),
                    ),
                    const SizedBox(height: 12),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Text(
                          'Order Total: \$${order.total.toStringAsFixed(2)}',
                          style: text.labelMedium?.copyWith(
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        FilledButton.icon(
                          onPressed: () {
                            HapticFeedback.mediumImpact();
                            Navigator.of(context).push(
                              MaterialPageRoute(
                                builder: (_) => const LiveTrackingScreen(),
                              ),
                            );
                          },
                          icon: const Icon(Icons.gps_fixed, size: 14),
                          label: const Text('Open Tracker'),
                          style: FilledButton.styleFrom(
                            backgroundColor: scheme.primary,
                            foregroundColor: scheme.onPrimary,
                            minimumSize: const Size(110, 32),
                            padding: const EdgeInsets.symmetric(horizontal: 12),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              );
            },
          ),
          ListenableBuilder(
            listenable: CartController.instance,
            builder: (context, _) {
              final cart = CartController.instance;
              final (orders, emptyTitle, emptyBody) = switch (_tab.index) {
                1 => (
                  cart.cancelledOrders,
                  'No cancelled orders',
                  'Orders you or the restaurant cancel will show up here.',
                ),
                2 => (
                  cart.draftOrders,
                  'No drafts',
                  'Carts you save without checking out will be kept here.',
                ),
                _ => (
                  cart.pastOrders,
                  'No completed orders yet',
                  'Once an order is delivered it will appear here, ready to reorder.',
                ),
              };

              if (orders.isEmpty) {
                return _EmptyState(title: emptyTitle, body: emptyBody);
              }
              return Column(
                children: [
                  for (final o in orders)
                    Padding(
                      padding: const EdgeInsets.only(
                        bottom: TastySpacing.gutterCard,
                      ),
                      child: _OrderCard(order: o),
                    ),
                ],
              );
            },
          ),
        ],
      ),
    );
  }
}

class _OrderCard extends StatelessWidget {
  const _OrderCard({required this.order});
  final OrderHistoryItem order;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          onTap: () {
            HapticFeedback.lightImpact();
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => OrderDetailsScreen(order: order),
              ),
            );
          },
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    ClipRRect(
                      borderRadius: TastyRadii.fullRadius,
                      child: SizedBox(
                        width: 40,
                        height: 40,
                        child: TastyFoodImage(path: 
                          order.image,
                          fit: BoxFit.cover,
                          errorBuilder: (_, __, ___) =>
                              Container(color: scheme.surfaceContainer),
                        ),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(order.restaurantName, style: text.titleSmall),
                          Text(order.date, style: text.labelMedium),
                        ],
                      ),
                    ),
                    Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
                  ],
                ),
                const SizedBox(height: 12),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 4,
                  ),
                  decoration: BoxDecoration(
                    color: TastyColors.successContainer.withValues(alpha: 0.6),
                    borderRadius: TastyRadii.fullRadius,
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        Icons.check_circle,
                        size: 14,
                        color: TastyColors.onSuccessContainer,
                      ),
                      const SizedBox(width: 4),
                      // Wraps rather than overflowing the pill at a large text
                      // scale — the status word stays whole either way.
                      Flexible(
                        child: Text(
                          'Delivered',
                          style: text.labelSmall?.copyWith(
                            color: TastyColors.onSuccessContainer,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
                Text(order.itemsDescription, style: text.bodyMedium),
                const SizedBox(height: 6),
                InkWell(
                  borderRadius: TastyRadii.smRadius,
                  onTap: () async {
                    HapticFeedback.lightImpact();
                    final messenger = ScaffoldMessenger.of(context);
                    try {
                      await shareReceiptPdf(order);
                    } catch (e) {
                      messenger.showSnackBar(
                        SnackBar(
                          content: Text('Could not generate receipt: $e'),
                          behavior: SnackBarBehavior.floating,
                        ),
                      );
                    }
                  },
                  child: Padding(
                    padding: const EdgeInsets.symmetric(vertical: 2),
                    child: Row(
                      children: [
                        Icon(
                          Icons.download,
                          size: 14,
                          color: scheme.onSurfaceVariant,
                        ),
                        const SizedBox(width: 4),
                        Flexible(
                          child: Text(
                            'Download Receipt',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: text.labelMedium,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                const Divider(height: 24),
                // Optional feedback on its own full-width row: it never
                // interrupts the customer, and it never competes with Reorder
                // for horizontal space at a large text scale.
                Align(
                  alignment: Alignment.centerLeft,
                  child: OrderRatingAction(
                    orderId: order.orderId,
                    restaurantName: order.restaurantName,
                    driverName: order.driverName,
                  ),
                ),
                LayoutBuilder(
                  builder: (context, footer) {
                    // Total and Reorder stack when the type is large: side by
                    // side, the button's own label pushed the row past the
                    // card edge at 320px / 2.0x.
                    final compact = isCompactLayout(
                      context,
                      footer.maxWidth + TastySpacing.marginPage * 2,
                    );
                    final total = Column(
                      mainAxisSize: MainAxisSize.min,
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('Total', style: text.labelMedium),
                        Text(
                          '\$${order.total.toStringAsFixed(2)}',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: text.titleLarge,
                        ),
                      ],
                    );
                    final reorder = FilledButton(
                      onPressed: () {
                        HapticFeedback.mediumImpact();
                        final cart = CartController.instance;
                        cart.clear();
                        cart.setRestaurant(
                          id: order.restaurantName,
                          name: order.restaurantName,
                        );
                        if (order.items.isNotEmpty) {
                          for (final item in order.items) {
                            cart.add(item);
                          }
                        } else {
                          cart.add(
                            CartItem(
                              id: '${order.restaurantName}-bundle',
                              name: order.itemsDescription,
                              price: order.total,
                              image: order.image,
                            ),
                          );
                        }
                        Navigator.of(context).push(
                          MaterialPageRoute(builder: (_) => const CartScreen()),
                        );
                      },
                      style: FilledButton.styleFrom(
                        backgroundColor: scheme.primary,
                        foregroundColor: scheme.onPrimary,
                        minimumSize: const Size(120, 40),
                        padding: const EdgeInsets.symmetric(horizontal: 16),
                      ),
                      child: const Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(Icons.refresh, size: 18),
                          SizedBox(width: 6),
                          Flexible(
                            child: Text(
                              'Reorder',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                        ],
                      ),
                    );

                    if (compact) {
                      return Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Align(alignment: Alignment.centerLeft, child: total),
                          const SizedBox(height: 10),
                          reorder,
                        ],
                      );
                    }
                    return Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      crossAxisAlignment: CrossAxisAlignment.center,
                      children: [
                        Flexible(child: total),
                        const SizedBox(width: TastySpacing.stackSm),
                        reorder,
                      ],
                    );
                  },
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Shown when the selected tab has no orders, so Cancelled and Drafts read as
/// deliberately empty rather than broken.
class _EmptyState extends StatelessWidget {
  const _EmptyState({required this.title, required this.body});
  final String title;
  final String body;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 40, horizontal: 24),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        children: [
          Container(
            width: 56,
            height: 56,
            decoration: BoxDecoration(
              color: scheme.primaryContainer.withValues(alpha: 0.18),
              shape: BoxShape.circle,
            ),
            child: Icon(
              Icons.receipt_long_outlined,
              color: scheme.onSurfaceVariant,
              size: 26,
            ),
          ),
          const SizedBox(height: TastySpacing.stackMd),
          Text(
            title,
            style: text.titleMedium?.copyWith(fontWeight: FontWeight.w700),
            textAlign: TextAlign.center,
          ),
          const SizedBox(height: 6),
          Text(
            body,
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            textAlign: TextAlign.center,
          ),
        ],
      ),
    );
  }
}
