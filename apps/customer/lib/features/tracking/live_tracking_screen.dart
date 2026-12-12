import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../domain/models/order_models.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../auth/sign_in_invitation.dart';
import '../calls/customer_calls.dart';
import '../chat/order_chat.dart';
import '../checkout/idempotency_key.dart';
import '../orders/order_problem_screen.dart';
import '../orders/order_words.dart';
import '../orders/rate_order_screen.dart';
import '../orders/pay_now.dart';
import '../session/customer_services.dart';
import '../../services/live_order_card.dart';
import 'customer_map.dart';
import 'order_timeline.dart';
import '../location/address_map_preview.dart';
import 'tracking_controller.dart';
import '../../l10n/tr.dart';

/// Following a real order.
///
/// Every fact here came from `/api/v1`: the reference, the items, the totals,
/// the stage, the driver's first name, their position, and the code the
/// customer reads out at the door. Where the backend has said nothing, this
/// screen says nothing - there is no stage that advances on a timer, no driver
/// name picked from a list, and no countdown computed locally.
///
/// The screen it replaces did all three, which meant a customer could be told
/// their food was two minutes away while it sat on a counter.
class LiveTrackingScreen extends StatefulWidget {
  const LiveTrackingScreen({super.key, this.orderId, this.justPlaced = false});

  /// A specific order, or the customer's active one when null.
  final String? orderId;

  /// Shown once, after placing: a quiet confirmation rather than a separate
  /// page to step through.
  final bool justPlaced;

  @override
  State<LiveTrackingScreen> createState() => _LiveTrackingScreenState();
}

class _LiveTrackingScreenState extends State<LiveTrackingScreen> {
  late final TrackingController _tracking = TrackingController(
    session: CustomerServices.instance.session,
    // Points are awarded by the server on delivery, and the order leaves
    // "on its way" - so both the ledger and the history are re-read. A
    // cancellation changes the history and earns nothing.
    onDelivered: () async {
      await CustomerServices.instance.rewards.load();
      await CustomerServices.instance.orders.load();
    },
    onCancelled: () => CustomerServices.instance.orders.load(),
    // Checks at once when the live-update server says the order moved
    // (G-20), and keeps the lock-screen card in step (CA-10).
    live: CustomerServices.instance.live,
    card: LiveOrderCard.instance,
  );

  /// The code the customer shows the driver.
  ///
  /// Held in memory for this screen only. Never written to preferences or
  /// analytics: it is a credential, and the backend will mint a fresh one on
  /// request if the app restarts.
  HandoverCode? _handover;
  HandoverAvailability? _handoverState;
  bool _issuing = false;

  /// One key per cancel intention, kept for a retry (audit CA-11).
  String? _cancelKey;
  bool _cancelling = false;
  String? _cancelError;

  @override
  void initState() {
    super.initState();
    _tracking.addListener(_onTracking);
    _tracking.start(orderId: widget.orderId);
  }

  @override
  void dispose() {
    _tracking.removeListener(_onTracking);
    _tracking.dispose();
    super.dispose();
  }

  void _onTracking() {
    if (!mounted) return;

    final order = _tracking.order;

    /*
     * The code does not outlive the delivery.
     *
     * Once the order is delivered or cancelled the number opened something
     * that has already happened; leaving it on screen invites somebody to
     * read out a credential that no longer means anything.
     */
    if (!_tracking.handoverCodeIsValid && _handover != null) {
      if (order != null) HandoverCodeKeeper.forget(order.id);
      _handover = null;
      _handoverState = null;
    }

    // The code already given for this order, shown again rather than
    // replaced (audit NF-087).
    if (_handover == null && order != null && _tracking.handoverCodeIsValid) {
      _handover = HandoverCodeKeeper.forOrder(order.id);
    }

    // Ask whether a code can be shown as soon as there is an order to ask
    // about, and again whenever the stage moves - not on every tracking
    // update. It used to be asked 2-3 times every 5-second poll until a code
    // was issued (audit CA-26).
    final stageKey = order == null ? null : '${order.id}|${order.status}|${_tracking.tracking?.stage}';
    if (order != null &&
        _handover == null &&
        !_issuing &&
        !_checkingHandover &&
        stageKey != _checkedStage &&
        !_tracking.isFinished) {
      _checkedStage = stageKey;
      _checkHandover(order.id);
    }

    // Delivered while watching: "How was it?" once, on its own (package
    // "After ordering"). The server says whether it was shown before.
    if (order != null && order.status == 'delivered' && !_ratingAsked) {
      _ratingAsked = true;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) unawaited(RatingPrompt.maybeShowFor(context, order));
      });
    }

    setState(() {});
  }

  bool _ratingAsked = false;

  /// The driver has the food: the map's line goes straight to the customer.
  bool get _collected => const ['pickedUp', 'toCustomer', 'arrived', 'handover'].contains(_tracking.tracking?.stage);

  /// The stage the handover code was last asked about (audit CA-26).
  String? _checkedStage;
  bool _checkingHandover = false;

  Future<void> _checkHandover(String orderId) async {
    _checkingHandover = true;
    final result = await CustomerServices.instance.session.ordering
        .handoverCodeAvailability(orderId);
    _checkingHandover = false;

    if (!mounted) return;

    // A failed check is asked again on the next update, not never.
    if (result.valueOrNull == null) _checkedStage = null;

    setState(() => _handoverState = result.valueOrNull);
  }

  Future<void> _issueHandover() async {
    final order = _tracking.order;
    if (order == null || _issuing) return;

    setState(() => _issuing = true);

    final result =
        await CustomerServices.instance.session.ordering.issueHandoverCode(order.id);

    if (!mounted) return;

    final issued = result.valueOrNull;
    if (issued != null) HandoverCodeKeeper.keep(order.id, issued);

    setState(() {
      _issuing = false;
      _handover = issued;
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final session = CustomerServices.instance.session;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Your order')),
      ),
      body: !session.isAuthenticated
          ? ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                  headline: tr('Sign in to follow an order'),
                  detail: tr('Your orders live with your account, not on this device.'),
                ),
              ],
            )
          : _body(context),
    );
  }

  Widget _body(BuildContext context) {
    if (!_tracking.hasOrder) {
      return SingleChildScrollView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Center(
          child: _tracking.isLoading
              ? const CircularProgressIndicator()
              // A failed load says so, with a retry (audit CA-25), instead of
              // claiming nothing is on its way.
              : _tracking.failure != null
              ? Column(
                  key: const Key('tracking-load-failed'),
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      _tracking.failure!.message,
                      textAlign: TextAlign.center,
                      style: Theme.of(context).textTheme.bodyLarge,
                    ),
                    const SizedBox(height: TastySpacing.stackMd),
                    FilledButton(
                      onPressed: () => _tracking.start(orderId: widget.orderId),
                      child: Text(tr('Try again')),
                    ),
                  ],
                )
              : Text(
                  tr('Nothing on its way right now.'),
                  key: const Key('tracking-no-order'),
                  style: Theme.of(context).textTheme.bodyLarge,
                ),
        ),
      );
    }

    final order = _tracking.order!;

    return RefreshIndicator(
      onRefresh: _tracking.refresh,
      child: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          if (widget.justPlaced) _placed(context, order),
          _status(context, order),
          // When each step happened (package "After ordering"), from the
          // server's history; steps still to come without a time.
          if (_tracking.tracking != null && !order.isScheduled) ...[
            const SizedBox(height: TastySpacing.gutterCard),
            OrderTimeline(
              history: _tracking.tracking!.statusHistory,
              status: order.status,
              pickup: order.isPickup,
            ),
          ],
          // Delivered: rate and tip, or report a problem (package "After
          // ordering"). Cancelled: a problem can be reported too.
          if (order.status == 'delivered' || order.status == 'cancelled') ...[
            const SizedBox(height: TastySpacing.gutterCard),
            _afterCard(context, order),
          ],
          // Not paid yet: a way to pay from here (customer app audit P0
          // item 6), not only from the checkout that was left.
          if (order.canPayNow) ...[
            const SizedBox(height: TastySpacing.gutterCard),
            _payNowCard(context, order),
          ],
          // Cancelled: why, what happens to the money, and what next (P0
          // item 7) - not a bare "Cancelled".
          if (order.status == 'cancelled') ...[
            const SizedBox(height: TastySpacing.gutterCard),
            _cancelledCard(context, order),
          ],
          // Another order on its way at the same time (G-124): an order
          // for later released while this one was being delivered.
          ..._alsoOnItsWay(context, order),
          // Collected at the restaurant (TL-050): where, with directions.
          if (order.isPickup && order.status != 'cancelled') ...[
            const SizedBox(height: TastySpacing.gutterCard),
            _pickupCard(context, order),
          ],
          // A cancelled order has nothing to show on a map (TL-041).
          if (order.status != 'cancelled') ...[
            const SizedBox(height: TastySpacing.gutterCard),
            CustomerMap(markers: _markers(), collected: _collected),
          ],
          const SizedBox(height: TastySpacing.gutterCard),
          if (_tracking.driverFirstName != null && !_tracking.isFinished) ...[
            _driver(context),
            const SizedBox(height: TastySpacing.gutterCard),
          ],
          // The chat stays open for 30 minutes after delivery ("I left it
          // with the guard"), after the driver card has gone.
          if (_tracking.isFinished && (_tracking.tracking?.chatAvailable ?? false)) ...[
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton.icon(
                key: const Key('tracking-chat-after'),
                icon: Badge(
                  isLabelVisible: (_tracking.tracking?.chatUnread ?? 0) > 0,
                  label: Text('${_tracking.tracking?.chatUnread ?? 0}'),
                  child: const Icon(Icons.chat_bubble_outline),
                ),
                label: Text(tr('Messages with your driver')),
                onPressed: () async {
                  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OrderChatScreen(orderId: order.id)));
                  unawaited(_tracking.refresh());
                },
              ),
            ),
            const SizedBox(height: TastySpacing.gutterCard),
          ],
          // No driver hands a pickup over, so no handover code (TL-050).
          if (!_tracking.isFinished && !order.isPickup) ...[
            _handoverCard(context),
            const SizedBox(height: TastySpacing.gutterCard),
          ],
          // Until the restaurant accepts, the customer can still change
          // their mind (audit CA-11).
          if (order.status == 'placed') ...[
            _cancelCard(context, order),
            const SizedBox(height: TastySpacing.gutterCard),
          ],
          _receipt(context, order),
        ],
      ),
    );
  }

  /// After the order: "Rate and tip" once delivered, and "Get help with
  /// this order" (package "After ordering").
  Widget _afterCard(BuildContext context, CustomerOrder order) {
    return Column(
      key: const Key('tracking-after'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (order.status == 'delivered')
          FilledButton.tonalIcon(
            key: const Key('tracking-rate'),
            icon: const Icon(Icons.star_outline),
            label: Text(tr('Rate your order')),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute<bool>(builder: (_) => RateOrderScreen(order: order)),
            ),
          ),
        const SizedBox(height: TastySpacing.stackSm),
        OutlinedButton.icon(
          key: const Key('tracking-get-help'),
          icon: const Icon(Icons.support_agent),
          label: Text(tr('Get help with this order')),
          onPressed: () => Navigator.of(context).push(
            MaterialPageRoute<void>(builder: (_) => OrderProblemScreen(order: order)),
          ),
        ),
      ],
    );
  }

  Widget _payNowCard(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final due = order.paymentDueAt;

    return Container(
      key: const Key('tracking-pay-now'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: TastyRadii.xxlRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            due == null
                ? tr('The restaurant gets your order once it is paid.')
                : tr('The restaurant gets your order once it is paid. Pay before {time}.', {'time': _time(due.toLocal())}),
            style: text.bodyMedium?.copyWith(color: scheme.onPrimaryContainer),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          PayNowButton(order: order, onDone: _tracking.refresh),
        ],
      ),
    );
  }

  Widget _cancelledCard(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final reason = OrderWords.cancellationReason(order);

    return Container(
      key: const Key('tracking-cancelled'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Sorry, this order was cancelled'), style: text.titleMedium),
          if (reason != null) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Text(reason, key: const Key('tracking-cancel-reason'), style: text.bodyMedium),
          ],
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            OrderWords.moneyAfterCancel(order),
            key: const Key('tracking-cancel-money'),
            style: text.bodyMedium?.copyWith(fontWeight: FontWeight.w600),
          ),
          const SizedBox(height: TastySpacing.stackMd),
          OutlinedButton(
            key: const Key('tracking-order-elsewhere'),
            onPressed: () => Navigator.of(context).popUntil((route) => route.isFirst),
            child: Text(tr('Find something else to eat')),
          ),
        ],
      ),
    );
  }

  /// Where to collect a pickup order (TL-050): the restaurant, its address
  /// and directions to it.
  Widget _pickupCard(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final t = _tracking.tracking;
    final restaurant = t?.pickupRestaurant ?? order.restaurant ?? tr('the restaurant');
    final address = (t?.pickupAddress ?? '').trim();
    return Container(
      key: const Key('tracking-pickup'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Collect it at'), style: text.labelMedium),
          const SizedBox(height: 4),
          Text([restaurant, if ((order.branch ?? '').isNotEmpty && order.branch != restaurant) order.branch!].join(' · '),
              style: text.titleSmall),
          if (address.isNotEmpty) ...[
            const SizedBox(height: 2),
            Text(address, key: const Key('tracking-pickup-address'), style: text.bodyMedium),
          ],
          const SizedBox(height: 6),
          TextButton.icon(
            key: const Key('tracking-pickup-directions'),
            style: TextButton.styleFrom(padding: EdgeInsets.zero),
            icon: const Icon(Icons.directions_outlined, size: 18),
            label: Text(tr('Get directions')),
            onPressed: () async {
              final messenger = ScaffoldMessenger.maybeOf(context);
              final opened = await openDirections(
                lat: t?.pickupLat,
                lng: t?.pickupLng,
                query: [restaurant, if (address.isNotEmpty) address].join(', '),
              );
              if (!opened) {
                messenger?.showSnackBar(SnackBar(content: Text(tr('No maps app could open the directions.'))));
              }
            },
          ),
        ],
      ),
    );
  }

  /// The customer's other orders on their way, each a tap away (G-124).
  List<Widget> _alsoOnItsWay(BuildContext context, CustomerOrder order) {
    final active = CustomerServices.instance.session.activeOrders;
    final seen = <String>{order.id};
    final others = <ActiveOrderRef>[
      for (final o in active)
        if (seen.add(o.id)) ActiveOrderRef(id: o.id, reference: o.reference),
      // Named only by reference, from an API that does not send them all.
      for (final o in active)
        for (final ref in o.alsoActive)
          if (seen.add(ref.id)) ref,
    ];

    if (others.isEmpty) return const [];

    return [
      const SizedBox(height: TastySpacing.stackSm),
      for (final other in others)
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: TextButton.icon(
            key: Key('tracking-also-active-${other.id}'),
            icon: const Icon(Icons.delivery_dining),
            label: Text(tr('Order {reference} is on its way too', {'reference': other.reference})),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(builder: (_) => LiveTrackingScreen(orderId: other.id)),
            ),
          ),
        ),
    ];
  }

  /// Markers, from backend coordinates only.
  List<MapMarker> _markers() {
    final t = _tracking.tracking;
    final markers = <MapMarker>[];

    if (t == null) return markers;

    if (t.pickupLat != null && t.pickupLng != null) {
      markers.add(
        MapMarker(
          id: 'pickup',
          lat: t.pickupLat!,
          lng: t.pickupLng!,
          label: t.pickupRestaurant ?? tr('Restaurant'),
          kind: MapMarkerKind.pickup,
        ),
      );
    }

    if (t.dropoffLat != null && t.dropoffLng != null) {
      markers.add(
        MapMarker(
          id: 'dropoff',
          lat: t.dropoffLat!,
          lng: t.dropoffLng!,
          label: t.dropoffAddress ?? tr('Your address'),
          kind: MapMarkerKind.dropoff,
        ),
      );
    }

    final driver = _tracking.driverPosition;

    // Only while the backend is sending a position. A marker left behind is a
    // claim that somebody is still standing there.
    if (driver != null) {
      markers.add(
        MapMarker(
          id: 'driver',
          lat: driver.lat,
          lng: driver.lng,
          label: _tracking.driverFirstName ?? tr('Your driver'),
          kind: MapMarkerKind.driver,
        ),
      );
    }

    return markers;
  }

  /// The confirmation shown after placing.
  ///
  /// It names the order and its current stage - the same label the status
  /// card below shows, rebuilt on every tracking update. It used to say "is
  /// with the restaurant" for ever, so once a driver had arrived the banner
  /// and the card contradicted each other.
  Widget _placed(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final cancelled = _tracking.order?.status == 'cancelled';

    return Container(
      key: const Key('tracking-just-placed'),
      margin: const EdgeInsets.only(bottom: TastySpacing.gutterCard),
      padding: const EdgeInsets.all(TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: TastyRadii.lgRadius,
      ),
      child: Row(
        children: [
          Icon(
            cancelled ? Icons.cancel_outlined : Icons.check_circle,
            color: scheme.onPrimaryContainer,
          ),
          const SizedBox(width: TastySpacing.stackSm),
          Expanded(
            child: Text(
              // The backend's reference, which is the one the restaurant and
              // the driver can both look up, and the stage the card shows.
              tr('Order {reference} · {status}', {
                'reference': order.reference,
                'status': _tracking.statusLabel,
              }),
              key: const Key('tracking-just-placed-text'),
              style: Theme.of(context)
                  .textTheme
                  .bodyMedium
                  ?.copyWith(color: scheme.onPrimaryContainer),
            ),
          ),
        ],
      ),
    );
  }

  Widget _status(BuildContext context, CustomerOrder order) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final updated = _tracking.updatedAt;

    return Container(
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(order.reference, style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant)),
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            _tracking.statusLabel,
            key: const Key('tracking-status'),
            style: text.titleLarge,
          ),
          if (_tracking.arrivingAt != null) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              // Only when the backend gave one. No local arithmetic.
              tr('Arriving around {arrivingAt}', {'arrivingAt': _time(_tracking.arrivingAt!)}),
              style: text.bodyMedium,
            ),
          ],
          const SizedBox(height: TastySpacing.stackSm),
          Row(
            children: [
              Icon(
                _tracking.failure == null ? Icons.sync : Icons.sync_problem,
                size: 14,
                color: scheme.onSurfaceVariant,
              ),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  // How old the facts are, because a customer watching a map
                  // deserves to know.
                  _tracking.failure != null
                      ? (updated == null
                          ? tr('Last update unavailable · reconnecting')
                          : tr('Last update {time} · reconnecting', {'time': _time(updated)}))
                      : (updated == null
                          ? tr('Updated just now')
                          : tr('Updated {time}', {'time': _time(updated)})),
                  key: const Key('tracking-freshness'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _driver(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return Container(
      key: const Key('tracking-driver'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Row(
        children: [
          CircleAvatar(
            backgroundColor: scheme.primaryContainer,
            child: Text(
              (_tracking.driverFirstName ?? '?').characters.first,
              style: TextStyle(color: scheme.onPrimaryContainer),
            ),
          ),
          const SizedBox(width: TastySpacing.stackMd),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                // A first name, which is what you need to greet somebody at a
                // gate. Not a surname, a photo or a plate.
                Text(_tracking.driverFirstName!, style: text.titleMedium),
                if (_tracking.driverVehicleType != null)
                  Text(
                    _tracking.driverVehicleType!,
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
              ],
            ),
          ),
          // Messages with the driver, beside the call (package "After
          // ordering"), with the number unread.
          if (_tracking.order != null && (_tracking.tracking?.chatAvailable ?? false))
            ChatWithDriverButton(
              orderId: _tracking.order!.id,
              unread: _tracking.tracking?.chatUnread ?? 0,
              onClosed: () => unawaited(_tracking.refresh()),
            ),
          // A call inside the app, over the internet: no number either way
          // (docs/ops/in-app-calls.md).
          if (_tracking.order != null) CallDriverButton(orderId: _tracking.order!.id),
          // A masked number when a provider supplies one; never the driver's
          // own. With none, no phone icon at all (customer app audit P0
          // item 8): "unavailable in this build" was developer wording.
          if (_tracking.driverContact != null)
            IconButton(
              key: const Key('tracking-call-driver'),
              icon: const Icon(Icons.call_outlined),
              onPressed: () async {
                final number = _tracking.driverContact!.replaceAll(RegExp(r'[^0-9+]'), '');
                if (number.isEmpty) return;
                try {
                  await launchUrl(Uri(scheme: 'tel', path: number));
                } catch (_) {
                  // No phone app: nothing to open.
                }
              },
              tooltip: tr('Call your driver'),
            ),
        ],
      ),
    );
  }

  Widget _cancelCard(BuildContext context, CustomerOrder order) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        OutlinedButton(
          key: const Key('tracking-cancel'),
          onPressed: _cancelling ? null : () => _confirmCancel(context, order),
          style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
          child: Text(_cancelling ? tr('Cancelling…') : tr('Cancel order')),
        ),
        if (_cancelError != null) ...[
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            _cancelError!,
            key: const Key('tracking-cancel-error'),
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        ],
      ],
    );
  }

  Future<void> _confirmCancel(BuildContext context, CustomerOrder order) async {
    final sure = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(tr('Cancel this order?')),
        // A paid mobile-money order is refunded, not "not charged".
        content: Text(
          OrderWords.isMobileMoney(order.paymentMethod) && order.paidAt != null
              ? tr('The restaurant has not started on it yet. Your payment will be refunded.')
              : tr('The restaurant has not started on it yet. Nothing is charged.'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: Text(tr('Keep my order')),
          ),
          FilledButton(
            key: const Key('tracking-cancel-confirm'),
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: Text(tr('Cancel order')),
          ),
        ],
      ),
    );

    if (sure != true || !mounted) return;

    setState(() {
      _cancelling = true;
      _cancelError = null;
    });

    _cancelKey ??= newIdempotencyKey();
    final result = await CustomerServices.instance.session.ordering
        .cancelOrder(order.id, idempotencyKey: _cancelKey!);

    if (!mounted) return;

    await result.fold(
      (_) async {
        _cancelKey = null;
        await _tracking.refresh();
      },
      (failure) async {
        // The restaurant may have accepted it a moment ago; the backend's
        // sentence says so.
        _cancelError = failure.message;
      },
    );

    if (mounted) setState(() => _cancelling = false);
  }

  Widget _handoverCard(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final code = _handover;
    final available = (_handoverState?.available ?? false) && _tracking.handoverCodeIsValid;

    return Container(
      key: const Key('tracking-handover'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Your handover code'), style: text.titleMedium),
          const SizedBox(height: TastySpacing.stackSm),
          if (code != null)
            SelectableText(
              code.code,
              key: const Key('tracking-handover-code'),
              style: text.displaySmall?.copyWith(letterSpacing: 8),
            )
          else if (!available)
            Text(
              // An honest waiting state. No number before there is a delivery
              // to hand anything over for.
              _handoverState?.reason ??
                  tr('Your code appears once a driver has collected your order.'),
              key: const Key('tracking-handover-waiting'),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            )
          else
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const Key('tracking-handover-issue'),
                onPressed: _issuing ? null : _issueHandover,
                style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(48)),
                child: Text(_issuing ? tr('Getting your code…') : tr('Show my code')),
              ),
            ),
          if (code != null) ...[
            if (code.expiresAt != null) ...[
              const SizedBox(height: 4),
              Text(
                tr('Valid until {time}', {
                  'time': MaterialLocalizations.of(context).formatTimeOfDay(TimeOfDay.fromDateTime(code.expiresAt!)),
                }),
                key: const Key('tracking-handover-expiry'),
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ],
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              tr('Read this out to your driver. Asking again gives you a new code and stops this one working.'),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
            TextButton(
              key: const Key('tracking-handover-rotate'),
              onPressed: _issuing
                  ? null
                  : () {
                      HapticFeedback.selectionClick();
                      _issueHandover();
                    },
              child: Text(tr('Get a new code')),
            ),
          ],
        ],
      ),
    );
  }

  Widget _receipt(BuildContext context, CustomerOrder order) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final totals = order.totals;

    return Container(
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(order.restaurant ?? tr('Your order'), style: text.titleMedium),
          const SizedBox(height: TastySpacing.stackSm),
          for (final line in order.items)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 2),
              child: Row(
                children: [
                  Expanded(child: Text('${line.quantity}× ${line.name}', style: text.bodyMedium)),
                  Text(_money(line.lineTotalCentimes), style: text.bodyMedium),
                ],
              ),
            ),
          if (totals != null) ...[
            const Divider(height: TastySpacing.stackMd * 1.5),
            _row(context, tr('Subtotal'), _money(totals.subtotalCentimes)),
            _row(context, tr('Delivery'), _money(totals.deliveryFeeCentimes)),
            if (totals.discountCentimes > 0)
              _row(context, tr('Points discount'), '−${_money(totals.discountCentimes)}'),
            // The tip chosen at checkout, and the amount to hand over or
            // pay with it - the same as checkout said (QA TL-058).
            if (order.amountDue > order.totalCentimes)
              _row(context, tr('Tip for your driver'), _money(order.amountDue - order.totalCentimes)),
            const SizedBox(height: TastySpacing.stackSm),
            _row(context, tr('Total'), _money(order.amountDue), emphasis: true),
            if (totals.deliveryFeeIsPlaceholder) ...[
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                // Said where somebody reads the number, not only in the docs.
                tr('The delivery fee depends on how far you are from the restaurant.'),
                key: const Key('tracking-fee-basis'),
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ],
          ],
        ],
      ),
    );
  }

  Widget _row(BuildContext context, String label, String value, {bool emphasis = false}) {
    final text = Theme.of(context).textTheme;
    final style = emphasis ? text.titleMedium : text.bodyMedium;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2),
      child: Row(
        children: [
          Expanded(child: Text(label, style: style)),
          Text(value, style: style),
        ],
      ),
    );
  }

  static String _money(int centimes) {
    final francs = centimes ~/ 100;
    final digits = francs.toString();
    final buffer = StringBuffer();

    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(' ');
      buffer.write(digits[i]);
    }

    return '$buffer FC';
  }

  static String _time(DateTime at) {
    final hour = at.hour.toString().padLeft(2, '0');
    final minute = at.minute.toString().padLeft(2, '0');

    return '$hour:$minute';
  }
}
