import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/shell_insets.dart';
import '../../domain/models/order_models.dart';
import '../../widgets/help_sheet.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';
import '../tracking/live_tracking_screen.dart';
import 'active_order_card.dart';
import 'order_rating_card.dart';
import 'order_receipt_screen.dart';
import 'order_words.dart';
import 'orders_controller.dart';
import 'pay_now.dart';
import 'reorder.dart';
import '../../l10n/tr.dart';

/// Every order this customer has placed, as the backend recorded it.
///
/// The screen it replaces shipped three seeded past orders that every install
/// displayed as though they belonged to whoever was holding the phone. A guest
/// now sees an invitation to sign in, because an order history is the clearest
/// possible claim about an account - and inventing one is the clearest
/// possible way to make the rest of the app untrustworthy.
class CustomerOrderHistoryScreen extends StatefulWidget {
  const CustomerOrderHistoryScreen({super.key});

  @override
  State<CustomerOrderHistoryScreen> createState() => _CustomerOrderHistoryScreenState();
}

class _CustomerOrderHistoryScreenState extends State<CustomerOrderHistoryScreen> {
  final _scroll = ScrollController();

  @override
  void initState() {
    super.initState();
    CustomerServices.instance.orders.load();
    _scroll.addListener(_onScroll);
    CustomerServices.instance.session.addListener(_onSessionChanged);
    // This tab is built when the app opens, so this is "the next time the
    // app opens" for a rating skipped last time (plan D3).
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) RatingPrompt.maybeAsk(context);
    });
  }

  /// Pull to refresh: the history, and the live state of the orders on
  /// their way (plan §2.12).
  Future<void> _refresh() async {
    await Future.wait([
      CustomerServices.instance.orders.load(),
      CustomerServices.instance.session.refreshActiveOrder(),
    ]);
  }

  /// The freshest copy of an order on its way: the session follows those
  /// live, the history list only when it is read.
  CustomerOrder _live(CustomerOrder order) {
    for (final active in CustomerServices.instance.session.activeOrders) {
      if (active.id == order.id) return active;
    }
    return order;
  }

  /// The Orders tab is built once, when the app opens, and used to keep the
  /// list it read then: an order placed later said "No orders yet" there
  /// while Profile > Order history showed it (TL-037). A new order on its
  /// way now reads the list again.
  String? _seenActive;

  void _onSessionChanged() {
    final session = CustomerServices.instance.session;
    final active = session.activeOrder?.id;
    if (active == _seenActive) return;
    _seenActive = active;
    final orders = CustomerServices.instance.orders;
    if (active != null && !orders.isLoading && !orders.orders.any((o) => o.id == active)) {
      orders.load();
    }
  }

  @override
  void dispose() {
    CustomerServices.instance.session.removeListener(_onSessionChanged);
    _scroll.removeListener(_onScroll);
    _scroll.dispose();
    super.dispose();
  }

  void _onScroll() {
    if (!_scroll.hasClients) return;

    // One screen's warning, so the next page is there by the time the list
    // reaches it.
    if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 400) {
      CustomerServices.instance.orders.loadMore();
    }
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final orders = CustomerServices.instance.orders;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Your orders'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([orders, CustomerServices.instance.session]),
        builder: (context, _) {
          if (orders.isGuest) {
            // Scrollable: at 320px and 2.0 text scaling the invitation is
            // taller than the viewport, and a card that cannot be read is
            // worse than one that scrolls.
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                key: const Key('history-guest'),
                icon: Icons.receipt_long_outlined,
                headline: tr('Your orders live with your account'),
                detail: tr('Sign in to see what you have ordered before, follow a delivery and collect points.'),
                  onSignIn: () async {
                    if (await showAuthGate(context)) await orders.load();
                  },
                ),
              ],
            );
          }

          if (orders.orders.isEmpty && orders.isLoading) {
            return const Center(child: CircularProgressIndicator());
          }

          // Both messages can be pulled to try again (plan §2.12).
          if (orders.failure != null && orders.orders.isEmpty) {
            return RefreshIndicator(
              onRefresh: _refresh,
              child: _Message(
                key: const Key('history-failed'),
                headline: tr('We could not load your orders'),
                detail: orders.failure!.message,
                action: tr('Try again'),
                onAction: orders.load,
              ),
            );
          }

          if (orders.orders.isEmpty) {
            return RefreshIndicator(
              onRefresh: _refresh,
              child: _Message(
                key: Key('history-empty'),
                headline: tr('No orders yet'),
                detail: tr('When you order something, it will show up here.'),
              ),
            );
          }

          return RefreshIndicator(
            onRefresh: _refresh,
            child: ListView(
              controller: _scroll,
              // The last order clears the tab bar and the order card above
              // it (staging QA Q4, P11).
              padding: EdgeInsets.fromLTRB(
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage + ShellBottomInset.of(context),
              ),
              children: [
                if (orders.active.isNotEmpty) ...[
                  // Active and scheduled orders first (TL-037).
                  _heading(context, tr('Active')),
                  for (final order in orders.active)
                    _OrderCard(
                      order: order,
                      live: _live(order),
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => LiveTrackingScreen(orderId: order.id),
                        ),
                      ),
                    ),
                  const SizedBox(height: TastySpacing.stackMd),
                ],
                if (orders.past.isNotEmpty) ...[
                  _heading(context, tr('Past orders')),
                  for (final order in orders.past)
                    _OrderCard(
                      order: order,
                      onTap: () => Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => OrderReceiptScreen(orderId: order.id),
                        ),
                      ),
                    ),
                ],
                if (orders.isLoading)
                  const Padding(
                    padding: EdgeInsets.all(TastySpacing.stackMd),
                    child: Center(child: CircularProgressIndicator()),
                  )
                // Scrolling near the end loads the next page; this is for
                // a list too short to scroll, or a customer who would
                // rather tap (plan §2.12).
                else if (orders.hasMore)
                  Center(
                    child: TextButton(
                      key: const Key('history-load-more'),
                      onPressed: orders.loadMore,
                      child: Text(tr('Load more')),
                    ),
                  ),
              ],
            ),
          );
        },
      ),
    );
  }

  Widget _heading(BuildContext context, String label) => Padding(
        padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
        child: Text(label, style: Theme.of(context).textTheme.titleMedium),
      );
}

class _OrderCard extends StatelessWidget {
  const _OrderCard({required this.order, required this.onTap, this.live});

  final CustomerOrder order;
  final VoidCallback onTap;

  /// The same order as the session follows it live, for one on its way.
  final CustomerOrder? live;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final now = live ?? order;
    final window = now.isActive ? ActiveOrderCard.window(now) : null;
    final past = !OrdersController.isOpen(order);

    return Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.gutterCard),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        child: InkWell(
          borderRadius: TastyRadii.xxlRadius,
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        // The restaurant's name as it was when the order was
                        // placed, from the order's own snapshot.
                        order.restaurant ?? tr('Your order'),
                        style: text.titleMedium,
                      ),
                    ),
                    Text(order.reference, style: text.labelSmall?.copyWith(
                      color: scheme.onSurfaceVariant,
                    )),
                  ],
                ),
                const SizedBox(height: 4),
                Text(
                  '${order.itemCount == 1 ? tr('1 item') : tr('{count} items', {'count': order.itemCount})} · '
                      // With the tip chosen at checkout (QA TL-058).
                      '${_money(order.amountDue)}',
                  style: text.bodyMedium,
                ),
                const SizedBox(height: 4),
                // On one line when both fit; the date goes under the status
                // on a narrow phone rather than off the card.
                Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: 8,
                  runSpacing: 4,
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                      decoration: BoxDecoration(
                        color: order.isActive
                            ? scheme.primaryContainer
                            : scheme.surfaceContainerHighest,
                        borderRadius: TastyRadii.fullRadius,
                      ),
                      child: Text(
                        // The backend's status, not a stage this app decided.
                        // An unpaid mobile-money order says so (customer app
                        // audit P0 item 6): the restaurant has not got it.
                        now.canPayNow ? tr('Waiting for payment') : _statusLabel(now.status),
                        style: text.labelSmall?.copyWith(
                          color: order.isActive
                              ? scheme.onPrimaryContainer
                              : scheme.onSurfaceVariant,
                        ),
                      ),
                    ),
                    // An order for later shows the time it is for (G-124).
                    if (order.scheduledFor != null)
                      Text(
                        tr('For {time}', {'time': OrderWords.scheduledWhen(order)}),
                        key: Key('history-scheduled-${order.id}'),
                        style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
                      )
                    else if (order.placedAt != null)
                      Text(
                        _date(order.placedAt!),
                        style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                  ],
                ),
                // On its way: the same sentence and window as the card on
                // Home (plan §2.12).
                if (now.isActive && !now.canPayNow) ...[
                  const SizedBox(height: TastySpacing.stackSm),
                  Text(
                    ActiveOrderCard.sentence(now),
                    key: Key('history-live-${order.id}'),
                    style: text.bodyMedium,
                  ),
                  if (window != null)
                    Text(
                      window,
                      key: Key('history-window-${order.id}'),
                      style: text.titleSmall?.copyWith(fontWeight: FontWeight.w700),
                    ),
                ],
                if (order.canPayNow) ...[
                  const SizedBox(height: TastySpacing.stackSm),
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: PayNowButton(
                      order: order,
                      onDone: () => CustomerServices.instance.orders.load(),
                    ),
                  ),
                ],
                // Done: the same again, or help with it (plan RO2, S1).
                if (past) ...[
                  const SizedBox(height: 4),
                  Wrap(
                    spacing: 8,
                    children: [
                      if (order.status == 'delivered')
                        TextButton.icon(
                          key: Key('history-order-again-${order.id}'),
                          style: TextButton.styleFrom(padding: const EdgeInsets.symmetric(horizontal: 4)),
                          icon: const Icon(Icons.replay, size: 18),
                          label: Text(tr('Order again')),
                          onPressed: () => reorderOrder(context, order),
                        ),
                      TextButton.icon(
                        key: Key('history-help-${order.id}'),
                        style: TextButton.styleFrom(padding: const EdgeInsets.symmetric(horizontal: 4)),
                        icon: const Icon(Icons.support_agent_outlined, size: 18),
                        label: Text(tr('Help')),
                        onPressed: () => showOrderHelpSheet(
                          context,
                          order,
                          onChanged: () => CustomerServices.instance.orders.load(),
                        ),
                      ),
                    ],
                  ),
                ],
              ],
            ),
          ),
        ),
      ),
    );
  }

  static String _statusLabel(String status) => switch (status) {
        'scheduled' => tr('Scheduled'),
        'placed' => tr('Sent to the restaurant'),
        'accepted' => tr('Accepted'),
        'preparing' => tr('Being prepared'),
        'ready' => tr('Ready'),
        'dispatched' => tr('With a driver'),
        'picked_up' => tr('On the way'),
        'delivered' => tr('Delivered'),
        'cancelled' => tr('Cancelled'),
        _ => status,
      };
}

class _Message extends StatelessWidget {
  const _Message({
    super.key,
    required this.headline,
    required this.detail,
    this.action,
    this.onAction,
  });

  final String headline;
  final String detail;
  final String? action;
  final Future<void> Function()? onAction;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    // Centred when it fits, scrollable when it does not - which it does not at
    // 320px with 2.0 text scaling.
    return SingleChildScrollView(
      // Always scrollable, so it can be pulled to refresh.
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      child: Center(
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(headline, style: text.titleMedium, textAlign: TextAlign.center),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              detail,
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
            if (action != null) ...[
              const SizedBox(height: TastySpacing.stackMd),
              FilledButton(
                onPressed: onAction == null ? null : () => onAction!(),
                style: FilledButton.styleFrom(minimumSize: const Size(200, 48)),
                child: Text(action!),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

String _money(int centimes) {
  final francs = centimes ~/ 100;
  final digits = francs.toString();
  final buffer = StringBuffer();

  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(' ');
    buffer.write(digits[i]);
  }

  return '$buffer FC';
}

String _date(DateTime at) =>
    '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}';
