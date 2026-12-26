import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../../widgets/help_sheet.dart';
import '../auth/sign_in_invitation.dart';
import '../calls/customer_calls.dart';
import '../chat/order_chat.dart';
import '../checkout/idempotency_key.dart';
import '../orders/order_rating_card.dart';
import '../orders/order_receipt_screen.dart' show showDriverTipSheet;
import '../orders/order_words.dart';
import '../orders/pay_now.dart';
import '../orders/reorder.dart';
import '../rewards/invite_friend_card.dart';
import '../rewards/points_earned_line.dart';
import '../session/customer_services.dart';
import '../../services/live_order_card.dart';
import 'customer_map.dart';
import 'tracking_progress.dart';
import '../location/address_map_preview.dart';
import 'tracking_controller.dart';
import '../../l10n/tr.dart';
import '../catalogue/city_clock.dart';
import '../ads/home_ads.dart' show TrackingAdCard;
import '../../widgets/on_time_banner.dart';
import '../../widgets/arrived_illustration.dart';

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
///
/// With a map in the build, the map fills the top and the order sits on a
/// sheet over it that starts a little over half way up and drags to the top
/// (plan T1). Without one, or once the order is over, it is one list.
class LiveTrackingScreen extends StatefulWidget {
  const LiveTrackingScreen({super.key, this.orderId, this.justPlaced = false});

  /// A specific order, or the customer's active one when null.
  final String? orderId;

  /// Shown once, after placing: a quiet confirmation rather than a separate
  /// page to step through.
  final bool justPlaced;

  /// How long checks may fail before a "Refresh" is offered (plan T7).
  static const refreshAfter = Duration(minutes: 2);

  /// Where the sheet over the map starts, and how far down it goes.
  static const sheetStart = 0.55;

  /// The order this screen is showing, while it is open: a push about it is
  /// not announced again on top of the screen that already says it.
  static String? visibleOrderId;
  static const sheetLowest = 0.3;

  /// The restaurant's photo across the top when the build has no map.
  static const photoHeight = 230.0;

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

  /// "Keep waiting" on a very late order (plan S4): the offer steps aside
  /// for as long as this screen is open.
  bool _keptWaiting = false;
  String? _lateError;

  /// Wakes the screen when something time-based changes with no news from
  /// the server: the "Refresh" appearing (T7), the call-back window closing.
  Timer? _clock;

  @override
  void initState() {
    super.initState();
    _tracking.addListener(_onTracking);
    _tracking.start(orderId: widget.orderId);
  }

  @override
  void dispose() {
    if (LiveTrackingScreen.visibleOrderId == _tracking.order?.id) LiveTrackingScreen.visibleOrderId = null;
    _clock?.cancel();
    _tracking.removeListener(_onTracking);
    _tracking.dispose();
    super.dispose();
  }

  void _onTracking() {
    if (!mounted) return;
    LiveTrackingScreen.visibleOrderId = _tracking.order?.id;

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

    _setClock();
    setState(() {});
  }

  /// The next moment the screen changes on its own, if any.
  void _setClock() {
    _clock?.cancel();
    _clock = null;
    final now = TrackingController.now();
    final moments = <DateTime>[
      if (_tracking.failingSince != null) _tracking.failingSince!.add(LiveTrackingScreen.refreshAfter),
      // The call-back row goes when the server's window closes.
      if (_tracking.isFinished && _tracking.canCallDriverAt(now) && _tracking.callsAllowedUntil != null)
        _tracking.callsAllowedUntil!,
      // The late offer appearing (plan S4).
      if (!_tracking.isFinished && _tracking.order?.lateCancel != null) _tracking.order!.lateCancel!.opensAt,
    ].where((at) => at.isAfter(now)).toList()
      ..sort();
    if (moments.isEmpty) return;
    _clock = Timer(moments.first.difference(now) + const Duration(seconds: 1), () {
      if (mounted) setState(_setClock);
    });
  }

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

  /// A way to call the driver now, or null when there is none: inside the
  /// app when calls are set up, else a masked number when a provider gives
  /// one. Kept for a while after the end (docs/ops/in-app-calls.md): the
  /// driver may have the wrong door, or the customer a forgotten drink.
  VoidCallback? _callDriver(CustomerOrder order) {
    if (!_tracking.canCallDriverAt(TrackingController.now())) return null;
    final calls = CustomerCalls.current;
    if (calls != null) return () => unawaited(calls.controller.callDriverOfOrder(order.id));
    final contact = _tracking.driverContact;
    if (contact != null) return () => _dial(contact);
    return null;
  }

  static Future<void> _dial(String contact) async {
    final number = contact.replaceAll(RegExp(r'[^0-9+]'), '');
    if (number.isEmpty) return;
    try {
      await launchUrl(Uri(scheme: 'tel', path: number));
    } catch (_) {
      // No phone app: nothing to open.
    }
  }

  /// Help with this order (plan T4, S1): the choices that fit where it is.
  Future<void> _help(CustomerOrder order) => showOrderHelpSheet(
        context,
        order,
        promisedBy: order.arrival?.to ?? _tracking.arrivingAt,
        onCancel: order.status == 'placed' ? () => _confirmCancel(context, order) : null,
        onCallDriver: _callDriver(order),
        onChanged: _tracking.refresh,
      );

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final session = CustomerServices.instance.session;
    final order = _tracking.order;

    // Once there is an order: no bar. The map (or the restaurant's photo)
    // runs to the top with round back and help buttons over it, like
    // HungerStation.
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: session.isAuthenticated && order != null
          ? null
          : AppBar(
        leading: const BackButton(),
        title: Text(tr('Your order')),
        // Help is always one tap away while there is an order (plan T4).
        actions: [
          if (session.isAuthenticated && order != null)
            TextButton(
              key: const Key('tracking-help'),
              onPressed: () => _help(order),
              child: Text(tr('Help')),
            ),
        ],
      ),
      body: session.isAuthenticated && order != null
          ? Stack(
              // The body is positioned, so the stack must take the screen
              // rather than shrink to the round buttons over it.
              fit: StackFit.expand,
              children: [
                Positioned.fill(child: _body(context)),
                // Pinned to the top corners, over the map or the photo.
                Positioned(top: 0, left: 0, right: 0, child: _topButtons(context, order)),
              ],
            )
          : !session.isAuthenticated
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

  /// Back on the left, help (a headset) on the right, round, over the map
  /// or the photo.
  Widget _topButtons(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;

    Widget round({required Key key, required IconData icon, required String label, required VoidCallback onTap}) => Material(
          color: scheme.surface,
          shape: const CircleBorder(),
          elevation: 2,
          shadowColor: scheme.shadow,
          child: IconButton(key: key, icon: Icon(icon, size: 22), tooltip: label, onPressed: onTap),
        );

    return SafeArea(
      bottom: false,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
        child: Row(
          children: [
            round(
              key: const Key('tracking-back'),
              icon: Icons.arrow_back,
              label: MaterialLocalizations.of(context).backButtonTooltip,
              onTap: () => Navigator.of(context).maybePop(),
            ),
            const Spacer(),
            round(
              key: const Key('tracking-help'),
              icon: Icons.headset_mic_outlined,
              label: tr('Help'),
              onTap: () => _help(order),
            ),
          ],
        ),
      ),
    );
  }

  /// No map in this build: the restaurant's cover photo across the top
  /// (its logo, or a plain band, when it has none), and the cards over it.
  Widget _photoHeader(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final picture = order.restaurantCoverUrl ?? order.restaurantLogoUrl;

    return SizedBox(
      key: const Key('tracking-photo-header'),
      height: LiveTrackingScreen.photoHeight,
      child: picture == null
          ? ColoredBox(
              color: scheme.surfaceContainerHigh,
              child: Center(child: Icon(Icons.restaurant, size: 56, color: scheme.onSurfaceVariant)),
            )
          : Image.network(
              picture,
              fit: order.restaurantCoverUrl != null ? BoxFit.cover : BoxFit.contain,
              errorBuilder: (_, _, _) => ColoredBox(color: scheme.surfaceContainerHigh),
            ),
    );
  }

  /// The map fills the top while there is a delivery to watch on it.
  bool _mapOnTop(CustomerOrder order) =>
      (CustomerServices.instance.config.googleMapsConfigured ||
          (CustomerServices.instance.config.keyFreeMap && CustomerMap.boundsFor(_markers()) != null)) &&
      !_tracking.isFinished &&
      order.status != 'cancelled';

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

    if (_mapOnTop(order)) return _mapAndSheet(context, order);

    return RefreshIndicator(
      onRefresh: _tracking.refresh,
      child: ListView(
        padding: EdgeInsets.zero,
        children: [
          _photoHeader(context, order),
          Transform.translate(
            offset: const Offset(0, -24),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.marginPage),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: _cards(context, order, inlineMap: true),
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// The map edge to edge, and the order on a sheet over it (plan T1).
  Widget _mapAndSheet(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;

    return LayoutBuilder(
      builder: (context, constraints) => Stack(
        children: [
          Positioned.fill(
            child: CustomerMap(
              markers: _markers(),
              frameIds: _frameIds(),
              collected: _collected,
              fullBleed: true,
              height: constraints.maxHeight,
              bottomInset: constraints.maxHeight * LiveTrackingScreen.sheetStart,
            ),
          ),
          DraggableScrollableSheet(
            initialChildSize: LiveTrackingScreen.sheetStart,
            minChildSize: LiveTrackingScreen.sheetLowest,
            maxChildSize: 1,
            snap: true,
            snapSizes: const [LiveTrackingScreen.sheetStart],
            builder: (context, controller) => Material(
              key: const Key('tracking-sheet'),
              color: scheme.surface,
              elevation: 8,
              shadowColor: scheme.shadow,
              borderRadius: const BorderRadius.vertical(top: Radius.circular(TastyRadii.xl)),
              clipBehavior: Clip.antiAlias,
              child: ListView(
                controller: controller,
                padding: const EdgeInsets.fromLTRB(
                  TastySpacing.marginPage,
                  0,
                  TastySpacing.marginPage,
                  TastySpacing.marginPage,
                ),
                children: [
                  // The handle says the sheet moves; dragging anywhere on it
                  // does.
                  Center(
                    child: Container(
                      margin: const EdgeInsets.symmetric(vertical: 10),
                      width: 36,
                      height: 4,
                      decoration: BoxDecoration(
                        color: scheme.outlineVariant,
                        borderRadius: BorderRadius.circular(2),
                      ),
                    ),
                  ),
                  ..._cards(context, order, inlineMap: false),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// Before the driver has it: the restaurant and home. After: the driver
  /// and home (plan T1).
  List<String> _frameIds() => _collected ? const ['driver', 'dropoff'] : const ['pickup', 'dropoff'];

  /// The driver has the food: the map's line goes straight to the customer.
  bool get _collected =>
      _tracking.order?.status == 'picked_up' ||
      const ['pickedUp', 'toCustomer', 'arrived', 'handover'].contains(_tracking.tracking?.stage);

  List<Widget> _cards(BuildContext context, CustomerOrder order, {required bool inlineMap}) {
    const gap = SizedBox(height: TastySpacing.gutterCard);
    final finished = _tracking.isFinished;
    final failure = _tracking.deliveryFailureMessage;

    return [
      // Delivered: a tick, the time, the photo, points, rating, tip and
      // "Order again" (plan T5).
      if (order.status == 'delivered') ...[
        _delivered(context, order),
        gap,
      ],
      // The time card and, joined under it, the on-time promise (after this
      // time, the points come by themselves), like HungerStation's.
      if (order.onTime case final promise? when !finished && order.status != 'cancelled')
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _status(context, order, joined: true),
            OnTimeBanner.order(lateAfter: promise.lateAfter, points: promise.points, joined: true),
          ],
        )
      else
        _status(context, order),
      // The driver could not hand it over (plan D2): why, and two ways out.
      if (failure != null && order.status != 'delivered') ...[
        gap,
        _deliveryFailed(context, order, failure),
      ],
      // Very late (plan S4): cancel for a full refund or keep waiting - or,
      // once the driver has it, support.
      if (_lateRule(order) case final rule?) ...[
        gap,
        _lateCard(context, order, rule),
      ],
      // Not paid yet: a way to pay from here (customer app audit P0
      // item 6), not only from the checkout that was left.
      if (order.canPayNow) ...[
        gap,
        _payNowCard(context, order),
      ],
      // Cancelled: why, what happens to the money, and what next (P0
      // item 7) - not a bare "Cancelled".
      if (order.status == 'cancelled') ...[
        gap,
        _cancelledCard(context, order),
      ],
      // One promoted card while the order is on its way, marked Ad (design
      // benchmark, Dec 2026); nothing when the console has none.
      if (!finished && order.status != 'cancelled') ...[
        gap,
        const TrackingAdCard(),
      ],
      // Over: the driver can still be called for a while (in-app calls).
      if (finished && _callDriver(order) != null) ...[
        gap,
        _callBack(context, order),
      ],
      // The chat stays open for 30 minutes after delivery ("I left it with
      // the guard"), after the driver card has gone.
      if (finished && (_tracking.tracking?.chatAvailable ?? false)) ...[
        gap,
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
              await Navigator.of(context).push(
                MaterialPageRoute<void>(builder: (_) => OrderChatScreen(orderId: order.id)),
              );
              unawaited(_tracking.refresh());
            },
          ),
        ),
      ],
      // Another order on its way at the same time (G-124): an order
      // for later released while this one was being delivered.
      ..._alsoOnItsWay(context, order),
      // Collected at the restaurant (TL-050): where, with directions.
      if (order.isPickup && order.status != 'cancelled') ...[
        gap,
        _pickupCard(context, order),
      ],
      // The driver is in the time card; the handover code without a driver
      // name stands alone (T6).
      if (!finished && _tracking.driverFirstName == null && !order.isPickup && _tracking.handoverCodeIsValid) ...[
        gap,
        _handoverCard(context),
      ],
      // No map in this build: the places as words, where the map would be.
      if (inlineMap && !finished && order.status != 'cancelled') ...[
        gap,
        CustomerMap(markers: _markers(), frameIds: _frameIds(), collected: _collected),
      ],
      // Until the restaurant accepts, the customer can still change
      // their mind (audit CA-11).
      if (order.status == 'placed') ...[
        gap,
        _cancelCard(context, order),
      ],
      gap,
      _receipt(context, order),
    ];
  }

  /// The card look every block on this screen shares.
  Widget _card(BuildContext context, {Key? key, required Widget child, Color? color, bool outlined = true}) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      key: key,
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: color ?? scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: outlined ? Border.all(color: scheme.outlineVariant) : null,
      ),
      child: child,
    );
  }

  /// The order arrived (plan T5).
  Widget _delivered(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final at = _tracking.finishedAt;
    final now = DateTime.now();

    return _card(
      context,
      key: const Key('tracking-delivered'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          // The arrived picture (design benchmark, Dec 2026).
          const ArrivedIllustration(),
          const SizedBox(height: TastySpacing.stackMd),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(order.isPickup ? tr('You collected your order') : tr('Your order has arrived'), style: text.titleLarge),
                    if (at != null)
                      Text(
                        order.isPickup
                            ? tr('Collected at {time}', {'time': _time(CityClock.wall(at))})
                            : tr('Delivered at {time}', {'time': _time(CityClock.wall(at))}),
                        key: const Key('tracking-delivered-at'),
                        style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    // The on-time promise kept, or the points given for
                    // missing it, from the server.
                    if (order.onTime case final promise? when promise.onTime != null) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      _OnTimeBadge(onTime: promise.onTime!, points: promise.credited ? promise.points : 0),
                    ],
                  ],
                ),
              ),
              // The driver's photo at the door, small; tap for full size.
              if (order.proofPhotoUrl != null && !order.leftAtDoor) ...[
                const SizedBox(width: TastySpacing.stackMd),
                GestureDetector(
                  key: const Key('tracking-proof-thumb'),
                  onTap: () => showDialog<void>(
                    context: context,
                    builder: (_) => Dialog(
                      clipBehavior: Clip.antiAlias,
                      child: Image.network(order.proofPhotoUrl!, fit: BoxFit.contain, errorBuilder: (_, _, _) => const SizedBox(height: 120)),
                    ),
                  ),
                  child: ClipRRect(
                    borderRadius: TastyRadii.mdRadius,
                    child: Image.network(
                      order.proofPhotoUrl!,
                      width: 72,
                      height: 72,
                      fit: BoxFit.cover,
                      semanticLabel: tr('Delivery photo'),
                      errorBuilder: (_, _, _) => const SizedBox.shrink(),
                    ),
                  ),
                ),
              ],
            ],
          ),
          // Left at the door, with the driver's photo (feature #41).
          if (order.leftAtDoor) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Text(tr('Left at your door'), style: text.titleSmall),
            if (order.proofPhotoUrl != null) ...[
              const SizedBox(height: TastySpacing.stackSm),
              ClipRRect(
                borderRadius: TastyRadii.cardRadius,
                child: Image.network(
                  order.proofPhotoUrl!,
                  key: const Key('tracking-proof-photo'),
                  height: 200,
                  width: double.infinity,
                  fit: BoxFit.cover,
                  // A private link that expires within minutes: reopening
                  // the order gives a new one.
                  errorBuilder: (_, _, _) => Text(
                    tr('Open the order again to see the photo.'),
                    style: text.bodySmall,
                  ),
                ),
              ),
            ],
          ],
          // What it earned, from the ledger (plan A1).
          const SizedBox(height: TastySpacing.stackSm),
          PointsEarnedLine(order: order),
          // Rate it (audit G-111).
          OrderRatingCard(orderId: order.id),
          // Thank the driver within a day (tracker #54).
          if (order.canTipAt(now)) ...[
            const SizedBox(height: TastySpacing.stackSm),
            FilledButton.tonalIcon(
              key: const Key('tracking-add-tip'),
              icon: const Icon(Icons.volunteer_activism),
              label: Text(tr('Tip your driver')),
              onPressed: () => _addTip(order),
            ),
          ],
          const SizedBox(height: TastySpacing.stackSm),
          // The same dishes again, from today's menu (plan RO2).
          OutlinedButton.icon(
            key: const Key('tracking-order-again'),
            icon: const Icon(Icons.replay),
            label: Text(tr('Order again')),
            onPressed: () => reorderOrder(context, order),
          ),
          // Their referral code, to share (HungerStation comparison).
          const InviteFriendCard(),
        ],
      ),
    );
  }

  Future<void> _addTip(CustomerOrder order) async {
    final paid = await showDriverTipSheet(context, order);
    if (!paid || !mounted) return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('Thank you. All of your tip goes to your driver.'))),
    );
    await _tracking.refresh();
  }

  /// The driver could not hand the order over (plan D2).
  Widget _deliveryFailed(BuildContext context, CustomerOrder order, String message) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final call = _callDriver(order);

    return _card(
      context,
      key: const Key('tracking-delivery-failed'),
      color: scheme.errorContainer,
      outlined: false,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(Icons.error_outline, color: scheme.onErrorContainer),
              const SizedBox(width: TastySpacing.stackSm),
              Expanded(
                child: Text(
                  tr('Your driver could not hand over your order'),
                  style: text.titleMedium?.copyWith(color: scheme.onErrorContainer),
                ),
              ),
            ],
          ),
          const SizedBox(height: TastySpacing.stackSm),
          // The server's own sentence: why.
          Text(message, style: text.bodyMedium?.copyWith(color: scheme.onErrorContainer)),
          const SizedBox(height: TastySpacing.stackMd),
          Wrap(
            spacing: TastySpacing.stackSm,
            runSpacing: TastySpacing.stackSm,
            children: [
              if (call != null)
                FilledButton.icon(
                  key: const Key('tracking-failed-call'),
                  icon: const Icon(Icons.call),
                  label: Text(tr('Call driver')),
                  onPressed: call,
                ),
              OutlinedButton.icon(
                key: const Key('tracking-failed-help'),
                icon: const Icon(Icons.support_agent_outlined),
                label: Text(tr('Get help')),
                onPressed: () => _help(order),
              ),
            ],
          ),
        ],
      ),
    );
  }

  /// After the end, the driver can still be called for a while: the API
  /// allows it for 30 minutes (docs/ops/in-app-calls.md).
  Widget _callBack(BuildContext context, CustomerOrder order) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final name = _tracking.lastDriverFirstName ?? tr('your driver');
    final calls = CustomerCalls.current;

    return _card(
      context,
      key: const Key('tracking-call-back'),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(tr('Need to reach {name}?', {'name': name}), style: text.titleSmall),
                Text(
                  tr('You can call your driver for 30 minutes after the order ends.'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ],
            ),
          ),
          if (calls != null)
            CallDriverButton(orderId: order.id)
          else
            IconButton(
              key: const Key('tracking-call-driver'),
              icon: const Icon(Icons.call_outlined),
              tooltip: tr('Call your driver'),
              onPressed: _callDriver(order),
            ),
        ],
      ),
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
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            due == null
                ? tr('The restaurant gets your order once it is paid.')
                : tr('The restaurant gets your order once it is paid. Pay before {time}.', {'time': _time(CityClock.wall(due))}),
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
        borderRadius: TastyRadii.cardRadius,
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
        borderRadius: TastyRadii.cardRadius,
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
            const SizedBox(height: 4),
            Text(address, key: const Key('tracking-pickup-address'), style: text.bodyMedium),
          ],
          const SizedBox(height: 8),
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

  /// The time card (HungerStation's): the arrival window large with "On
  /// time" beside it, the four-step line, what is happening in words, and
  /// the driver with message and call once there is one.
  Widget _status(BuildContext context, CustomerOrder order, {bool joined = false}) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final updated = _tracking.updatedAt;
    final finished = _tracking.isFinished;
    final arrival = finished ? null : order.arrival;
    // Running late: the server says so, or the window has moved (plan T3).
    final late = arrival != null && (arrival.isLate || _tracking.windowExtensions > 0);
    final failingSince = _tracking.failingSince;
    final offerRefresh =
        failingSince != null && TrackingController.now().difference(failingSince) >= LiveTrackingScreen.refreshAfter;
    final cancelled = order.status == 'cancelled';
    final hasDriver = !finished && _tracking.driverFirstName != null;

    return Container(
      key: const Key('tracking-time-card'),
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: joined ? const BorderRadius.vertical(top: Radius.circular(12)) : TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          // The restaurant's messages, once it has written (it may ask
          // about a swap): the customer answers from here.
          RestaurantMessagesCard(orderId: order.id),
          Text(order.reference, style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant)),
          const SizedBox(height: TastySpacing.stackSm),
          if (arrival != null)
            Row(
              children: [
                // The server's window, large: the first thing to read. Always
                // one line (UI audit: a Flexible beside a Spacer only got half
                // the row, so "11:10 – 11:25" broke in two).
                Expanded(
                  child: Semantics(
                    label: late
                        ? tr('Running a little late. New time {from} – {to}', {
                            'from': _time(CityClock.wall(arrival.from)),
                            'to': _time(CityClock.wall(arrival.to)),
                          })
                        : tr('Arriving between {from} and {to}', {
                            'from': _time(CityClock.wall(arrival.from)),
                            'to': _time(CityClock.wall(arrival.to)),
                          }),
                    excludeSemantics: true,
                    child: FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: AlignmentDirectional.centerStart,
                      child: Text(
                        '${_time(CityClock.wall(arrival.from))} – ${_time(CityClock.wall(arrival.to))}',
                        key: const Key('tracking-window'),
                        maxLines: 1,
                        softWrap: false,
                        style: text.headlineSmall,
                      ),
                    ),
                  ),
                ),
                // Which clock, said once when the phone keeps another one, so
                // nobody reads the restaurant's time as their own (P10, R10).
                if (CityClock.phoneDiffers(arrival.from))
                  Tooltip(
                    key: const Key('tracking-city-time'),
                    triggerMode: TooltipTriggerMode.tap,
                    message: tr('Times are {city} time.', {'city': CityClock.cityOf(null)}),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 6),
                      child: Icon(Icons.info_outline, size: 18, color: scheme.onSurfaceVariant),
                    ),
                  ),
                const SizedBox(width: TastySpacing.stackSm),
                if (arrival.isOnTime && !late)
                  _chip(
                    context,
                    const Key('tracking-on-time'),
                    tr('On time'),
                    // The same green as the live-order card on the other screens.
                    dark ? const Color(0xFF1E4D2B) : const Color(0xFFE3F4E8),
                    dark ? const Color(0xFFA6E3B5) : const Color(0xFF1B6B34),
                  )
                else if (late)
                  _chip(context, const Key('tracking-late'), tr('Running late'), scheme.errorContainer, scheme.onErrorContainer),
              ],
            )
          else if (!finished && _tracking.arrivingAt != null)
            Text(
              // Only when the backend gave one. No local arithmetic.
              tr('Arriving around {arrivingAt}', {'arrivingAt': _time(CityClock.wall(_tracking.arrivingAt!))}),
              key: const Key('tracking-window'),
              style: text.titleLarge,
            ),
          if (!finished && !cancelled) ...[
            const SizedBox(height: TastySpacing.stackMd),
            TrackingProgress(key: const Key('tracking-timeline'), order: order, stage: _tracking.tracking?.stage),
          ],
          const SizedBox(height: TastySpacing.stackMd),
          Text(
            _tracking.statusLabel,
            key: const Key('tracking-status'),
            style: text.titleMedium,
          ),
          if (_statusDetail(order) case final detail?) ...[
            const SizedBox(height: 4),
            Text(detail, key: const Key('tracking-status-detail'), style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          ],
          // Moved twice, or late by the server's reckoning: help is offered,
          // not waited for (plan T3).
          if (!finished && arrival != null && (arrival.isLate || _tracking.windowExtensions >= 2)) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Container(
              key: const Key('tracking-late-help'),
              padding: const EdgeInsets.all(TastySpacing.stackMd),
              decoration: BoxDecoration(
                color: scheme.surfaceContainerLow,
                borderRadius: TastyRadii.cardRadius,
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Sorry for the wait. We can look into it for you.'),
                    style: text.bodyMedium,
                  ),
                  TextButton(
                    key: const Key('tracking-late-help-open'),
                    style: TextButton.styleFrom(padding: EdgeInsets.zero),
                    onPressed: () => _help(order),
                    child: Text(tr('Get help')),
                  ),
                ],
              ),
            ),
          ],
          // The driver, with message and call (T6), inside the card.
          if (hasDriver) ...[
            Divider(height: TastySpacing.gutterCard * 2, color: scheme.outlineVariant),
            _driverRow(context, order),
          ],
          // How old the facts are, small, only when it matters: news is late
          // or the connection is down.
          if (_tracking.failure != null || offerRefresh) ...[
            const SizedBox(height: TastySpacing.stackSm),
            Row(
              children: [
                Icon(Icons.sync_problem, size: 14, color: scheme.onSurfaceVariant),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    updated == null
                        ? tr('Last update unavailable · reconnecting')
                        : tr('Last update {time} · reconnecting', {'time': _time(CityClock.wall(updated))}),
                    key: const Key('tracking-freshness'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                ),
              ],
            ),
          ],
          // Two minutes without news: a way to ask now (plan T7). The last
          // state stays on screen meanwhile.
          if (offerRefresh)
            TextButton.icon(
              key: const Key('tracking-refresh'),
              style: TextButton.styleFrom(padding: EdgeInsets.zero),
              icon: const Icon(Icons.refresh, size: 18),
              label: Text(tr('Refresh')),
              onPressed: _tracking.isLoading ? null : _tracking.refresh,
            ),
        ],
      ),
    );
  }

  /// What is happening, in a sentence under the stage.
  String? _statusDetail(CustomerOrder order) {
    final restaurant = order.restaurant;
    if (restaurant == null || _tracking.isFinished || order.status == 'cancelled') return null;
    final driver = _tracking.driverFirstName;
    return switch (TrackingProgress.stepOf(order, stage: _tracking.tracking?.stage)) {
      0 => order.canPayNow ? null : tr('Waiting for {restaurant} to accept your order', {'restaurant': restaurant}),
      // The title already says it was accepted; nothing to repeat under it.
      1 => null,
      2 when order.isPickup => tr('Your order is ready at {restaurant}', {'restaurant': restaurant}),
      2 when driver != null => tr('{driver} picked it up from {restaurant}', {'driver': driver, 'restaurant': restaurant}),
      2 => null,
      _ => driver != null ? tr('{driver} is at your door', {'driver': driver}) : null,
    };
  }

  Widget _chip(BuildContext context, Key key, String label, Color background, Color foreground) {
    return Container(
      key: key,
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 3),
      decoration: BoxDecoration(color: background, borderRadius: BorderRadius.circular(999)),
      child: Text(
        label,
        style: Theme.of(context).textTheme.labelMedium?.copyWith(color: foreground, fontWeight: FontWeight.w600),
      ),
    );
  }

  /// The driver in the time card: first letter, first name and vehicle,
  /// then message and call as round buttons; once they have the order, the
  /// code to read out at the door (plan T6).
  Widget _driverRow(BuildContext context, CustomerOrder order) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final showCode = !order.isPickup && _tracking.handoverCodeIsValid;

    return Column(
      key: const Key('tracking-driver'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            CircleAvatar(
              radius: 22,
              backgroundColor: scheme.primary,
              child: Text(
                (_tracking.driverFirstName ?? '?').characters.first.toUpperCase(),
                style: text.titleMedium?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w700),
              ),
            ),
            const SizedBox(width: TastySpacing.stackMd),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  // A first name, which is what you need to greet somebody
                  // at a gate. Not a surname or a photo.
                  Text(_tracking.driverFirstName!, style: text.titleMedium),
                  if (_tracking.driverVehicleType != null)
                    Text(
                      _tracking.driverVehicleType!,
                      style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                ],
              ),
            ),
            // Messages with the driver, with the number unread.
            if (_tracking.tracking?.chatAvailable ?? false)
              ChatWithDriverButton(
                orderId: order.id,
                unread: _tracking.tracking?.chatUnread ?? 0,
                onClosed: () => unawaited(_tracking.refresh()),
              ),
            const SizedBox(width: 8),
            // A call inside the app, over the internet: no number either
            // way (docs/ops/in-app-calls.md).
            CallDriverButton(orderId: order.id),
            // A masked number when a provider supplies one; never the
            // driver's own. With none, no phone icon at all.
            if (_tracking.driverContact != null && CustomerCalls.current == null)
              IconButton.filledTonal(
                key: const Key('tracking-call-driver'),
                icon: const Icon(Icons.call_outlined),
                onPressed: () => _dial(_tracking.driverContact!),
                tooltip: tr('Call your driver'),
              ),
          ],
        ),
        if (showCode) ...[
          const SizedBox(height: TastySpacing.stackMd),
          _handoverContent(context),
        ],
      ],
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

  /// The late rule when its card is due now, or null.
  LateCancelRule? _lateRule(CustomerOrder order) {
    final rule = order.lateCancel;
    if (rule == null || _tracking.isFinished || order.status == 'cancelled' || order.isPickup) return null;
    if (!rule.isLateAt(TrackingController.now())) return null;
    if (_keptWaiting && !_pickedUp(order, rule)) return null;
    return rule;
  }

  static bool _pickedUp(CustomerOrder order, LateCancelRule rule) => order.status == 'picked_up' || rule.supportInstead;

  /// Nothing comes back for an order not paid yet, so the button does not
  /// promise a refund.
  static String _lateCancelLabel(LateCancelRule rule) =>
      rule.refundCentimes > 0 ? tr('Cancel and get a refund') : tr('Cancel order');

  /// "Your order is late": cancel it for a full refund or keep waiting, with
  /// what happens to the money; once the driver has it, support instead.
  Widget _lateCard(BuildContext context, CustomerOrder order, LateCancelRule rule) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final promised = rule.promisedBy;
    final pickedUp = _pickedUp(order, rule);

    return _card(
      context,
      key: const Key('tracking-late'),
      color: scheme.secondaryContainer,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(Icons.schedule, color: scheme.onSecondaryContainer),
              const SizedBox(width: TastySpacing.stackSm),
              Expanded(
                child: Text(
                  tr('Your order is late'),
                  style: text.titleMedium?.copyWith(color: scheme.onSecondaryContainer),
                ),
              ),
            ],
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            promised == null
                ? tr('We are sorry it is taking so long.')
                : tr('It should have arrived by {time}. We are sorry it is taking so long.', {'time': _time(promised)}),
            style: text.bodyMedium?.copyWith(color: scheme.onSecondaryContainer),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          if (pickedUp) ...[
            Text(
              tr('Your driver has it and is on the way, so it can no longer be cancelled. If something is wrong, our team can help.'),
              key: const Key('tracking-late-on-its-way'),
              style: text.bodyMedium?.copyWith(color: scheme.onSecondaryContainer),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            OutlinedButton(
              key: const Key('tracking-late-help'),
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              onPressed: () => _help(order),
              child: Text(tr('Contact support')),
            ),
          ] else ...[
            Text(
              OrderWords.moneyIfLateCancel(order, rule),
              key: const Key('tracking-late-money'),
              style: text.bodyMedium?.copyWith(color: scheme.onSecondaryContainer, fontWeight: FontWeight.w600),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            // Both choices the same weight (UI audit): a late order is no
            // reason to push the customer towards cancelling. The dialog
            // that follows still asks once more.
            OutlinedButton(
              key: const Key('tracking-late-cancel'),
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              onPressed: _cancelling ? null : () => _confirmLateCancel(context, order, rule),
              child: Text(_cancelling ? tr('Cancelling…') : _lateCancelLabel(rule), textAlign: TextAlign.center),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            OutlinedButton(
              key: const Key('tracking-late-wait'),
              style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
              onPressed: _cancelling
                  ? null
                  : () => setState(() {
                        _keptWaiting = true;
                        _lateError = null;
                      }),
              child: Text(tr('Keep waiting')),
            ),
            if (_lateError != null) ...[
              const SizedBox(height: TastySpacing.stackSm),
              Text(_lateError!, key: const Key('tracking-late-error'), style: text.bodyMedium?.copyWith(color: scheme.error)),
            ],
          ],
        ],
      ),
    );
  }

  Future<void> _confirmLateCancel(BuildContext context, CustomerOrder order, LateCancelRule rule) async {
    final sure = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        key: const Key('tracking-late-dialog'),
        title: Text(tr('Cancel this order?')),
        content: Text(
          [
            tr('Your order will not be delivered.'),
            OrderWords.moneyIfLateCancel(order, rule),
          ].join('\n\n'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: Text(tr('Keep waiting')),
          ),
          FilledButton(
            key: const Key('tracking-late-confirm'),
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: Text(_lateCancelLabel(rule)),
          ),
        ],
      ),
    );

    if (sure != true || !mounted) return;

    setState(() {
      _cancelling = true;
      _lateError = null;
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
        // A refusal is an answer: tapping again later is a new intention. A
        // lost answer keeps its key, so the retry is the same cancel.
        if (failure.code != ApiErrorCode.network) _cancelKey = null;
        _lateError = switch (failure.details['hint']) {
          // The phone's clock ran ahead of the server's.
          'restaurant_already_accepted' || 'not_late_enough' =>
            tr('Not yet: this order can be cancelled from {time}.', {'time': _time(rule.opensAt)}),
          // The driver picked it up a moment ago: the server's words, and
          // the card turns to support once the order is read again.
          _ => failure.message,
        };
        await _tracking.refresh();
      },
    );

    if (mounted) setState(() => _cancelling = false);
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

  /// The handover code on its own card: a delivery collected before the
  /// driver's name arrived.
  Widget _handoverCard(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: _handoverContent(context),
    );
  }

  /// "Your code: 4821", shown once the driver has collected the order (T6).
  Widget _handoverContent(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final code = _handover;
    final available = (_handoverState?.available ?? false) && _tracking.handoverCodeIsValid;

    return Column(
      key: const Key('tracking-handover'),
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
    );
  }

  /// What was ordered, folded away: the order's progress comes first.
  Widget _receipt(BuildContext context, CustomerOrder order) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final totals = order.totals;

    // A Material, not a coloured box: the tile's ink shows on it.
    return Material(
      color: scheme.surfaceContainerLowest,
      shape: RoundedRectangleBorder(
        borderRadius: TastyRadii.cardRadius,
        side: BorderSide(color: scheme.outlineVariant),
      ),
      clipBehavior: Clip.antiAlias,
      child: Theme(
        // No divider lines above and below the open tile.
        data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
        child: ExpansionTile(
          key: const Key('tracking-order-details'),
          tilePadding: const EdgeInsets.symmetric(horizontal: TastySpacing.gutterCard),
          childrenPadding: const EdgeInsets.fromLTRB(
            TastySpacing.gutterCard,
            0,
            TastySpacing.gutterCard,
            TastySpacing.gutterCard,
          ),
          expandedCrossAxisAlignment: CrossAxisAlignment.start,
          title: Text(order.restaurant ?? tr('Your order'), style: text.titleMedium),
          subtitle: Text(
            [
              tr('Order details'),
              _money(order.amountDue),
            ].join(' · '),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          children: [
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
              // A pick-up has no delivery (staging QA R10).
              if (!order.isPickup) _row(context, tr('Delivery'), _money(totals.deliveryFeeCentimes)),
              if (totals.discountCentimes > 0)
                _row(context, tr('Points discount'), '−${_money(totals.discountCentimes)}'),
              // The tip chosen at checkout, and the amount to hand over or
              // pay with it - the same as checkout said (QA TL-058).
              if (order.amountDue > order.totalCentimes)
                _row(context, tr('Tip for your driver'), _money(order.amountDue - order.totalCentimes)),
              const SizedBox(height: TastySpacing.stackSm),
              _row(context, tr('Total'), _money(order.amountDue), emphasis: true),
              if (totals.deliveryFeeIsPlaceholder && !order.isPickup) ...[
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  // Said where somebody reads the number, not only in the
                  // docs.
                  tr('The delivery fee depends on how far you are from the restaurant.'),
                  key: const Key('tracking-fee-basis'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ],
            ],
          ],
        ),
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


/// "Delivered on time" (blue), or "Late: N points added" when the promise
/// was missed and the points were given.
class _OnTimeBadge extends StatelessWidget {
  const _OnTimeBadge({required this.onTime, required this.points});

  final bool onTime;
  final int points;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final background = onTime ? (dark ? const Color(0xFF0C2A47) : const Color(0xFFE6F1FB)) : Theme.of(context).colorScheme.surfaceContainerHigh;
    final ink = onTime ? (dark ? const Color(0xFFB5D4F4) : const Color(0xFF0C447C)) : Theme.of(context).colorScheme.onSurface;
    final label = onTime
        ? tr('Delivered on time')
        : points > 0
            ? tr('A little late: {points} points added', {'points': points})
            : tr('A little late');
    return Container(
      key: Key(onTime ? 'tracking-on-time' : 'tracking-late-badge'),
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(color: background, borderRadius: TastyRadii.smRadius),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(onTime ? Icons.verified_user_outlined : Icons.stars_outlined, size: 16, color: ink),
          const SizedBox(width: 6),
          Flexible(child: Text(label, style: Theme.of(context).textTheme.labelMedium?.copyWith(color: ink, fontWeight: FontWeight.w700))),
        ],
      ),
    );
  }
}
