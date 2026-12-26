import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../domain/models/pending_action.dart';
import '../../services/navigation_handoff.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_map.dart';
import '../../ui/driver_ui.dart';
import '../../ui/map_sheet.dart';
import '../calls/driver_calls.dart';
import '../chat/delivery_chat_screen.dart';
import '../handover/handover_sheet.dart';
import 'delivery_steps.dart';
import 'help_sheet.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';

/// The active delivery, map first.
///
/// The map shows the driver, the restaurant and - once the backend has
/// released it - the customer, with a line for the leg being driven. The
/// sheet over it shows the current step, the one action for the next step,
/// and Navigate, Call and Help; the full details open below.
///
/// The stage, its label and the single action all come from the server. This
/// screen chooses a layout for them and nothing else - there is no local
/// notion of "what comes next" that could disagree with the backend after a
/// cancellation or a reassignment.
class DeliveryScreen extends StatefulWidget {
  const DeliveryScreen({
    super.key,
    required this.delivery,
    this.navigation = const NavigationHandoff(),
    this.alsoCarrying = const [],
  });

  final ActiveDelivery delivery;

  /// The other orders on this trip (grouped deliveries, tracker G-124).
  final List<CarriedDelivery> alsoCarrying;

  /// Injectable so a test can check which coordinates are handed over without
  /// a platform channel to open them with.
  final NavigationHandoff navigation;

  static String _formatTime(DateTime value) {
    final local = value.toLocal();
    final hour = local.hour.toString().padLeft(2, '0');
    final minute = local.minute.toString().padLeft(2, '0');
    return '$hour:$minute';
  }

  @override
  State<DeliveryScreen> createState() => _DeliveryScreenState();
}

class _DeliveryScreenState extends State<DeliveryScreen> {
  bool _expanded = true;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final delivery = widget.delivery;
    final navigation = widget.navigation;
    final alsoCarrying = widget.alsoCarrying;
    final size = MediaQuery.sizeOf(context);
    final pending = session.pendingActionsFor(delivery.id);

    return PopScope(
      // Back must not drop a driver out of an active delivery mid-write.
      canPop: false,
      child: Scaffold(
        backgroundColor: TastyColors.surfaceContainer,
        body: Stack(
          children: [
            Positioned.fill(
              child: _DeliveryMap(
                delivery: delivery,
                session: session,
                padding: EdgeInsets.only(
                  top: MediaQuery.paddingOf(context).top + 72,
                  bottom: size.height * (_expanded ? DriverMapSheet.openFraction : DriverMapSheet.closedFraction),
                ),
              ),
            ),

            // The order, top left, where it can be read out to the restaurant.
            Positioned(
              top: 0,
              left: 0,
              right: 0,
              child: SafeArea(
                bottom: false,
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
                  child: Align(
                    alignment: Alignment.centerLeft,
                    child: _MapChip(
                      key: const Key('delivery-reference'),
                      icon: Icons.receipt_long,
                      label: delivery.orderReference ?? l.delivery,
                    ),
                  ),
                ),
              ),
            ),

            Align(
              alignment: Alignment.bottomCenter,
              child: DriverMapSheet(
                expanded: _expanded,
                onExpandedChanged: (value) => setState(() => _expanded = value),
                summary: [
                  if (session.syncStatus == SyncStatus.retrying || session.syncStatus == SyncStatus.offline) ...[
                    DriverBanner(message: l.offlineDeliverySafe, tone: BannerTone.warning),
                    const SizedBox(height: 12),
                  ],

                  if (session.banner != null) ...[
                    DriverBanner(message: session.banner!, tone: BannerTone.error, onDismiss: session.clearBanner),
                    const SizedBox(height: 12),
                  ],

                  _StageHeader(delivery: delivery),
                  const SizedBox(height: 12),
                  _CurrentStop(delivery: delivery),
                  // What the customer asked for at the door, where it cannot
                  // be missed: highlighted, above the buttons.
                  if (delivery.stage.hasCustomerOrder && (delivery.dropoff?.instructions ?? '').isNotEmpty) ...[
                    const SizedBox(height: 10),
                    _CustomerNote(note: delivery.dropoff!.instructions!),
                  ],
                  const SizedBox(height: 14),
                  _QuickActions(delivery: delivery, session: session, navigation: navigation),

                  // What was tapped with no signal, waiting to be sent (DA-17).
                  if (pending.isNotEmpty) ...[
                    const SizedBox(height: 14),
                    _PendingActionsCard(session: session, actions: pending),
                  ],
                ],
                details: [
                  // Carrying more than one order (G-124): the others, each
                  // with its own code, shown when their turn comes.
                  if (alsoCarrying.isNotEmpty) ...[
                    KeyedSubtree(
                      key: const Key('also-carrying'),
                      child: _Card(
                        title: l.alsoOnThisTrip,
                        children: [
                          for (final other in alsoCarrying)
                            DriverDetailRow(
                              icon: Icons.layers_outlined,
                              label: other.orderReference ?? l.delivery,
                              value: [
                                other.stageLabel,
                                if ((other.restaurant ?? '').isNotEmpty) other.restaurant!,
                                if ((other.dropoffArea ?? '').isNotEmpty) other.dropoffArea!,
                              ].join(' · '),
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 14),
                  ],

                  // The stop being driven to comes first.
                  if (delivery.stage.hasCustomerOrder) ...[
                    _DropoffCard(delivery: delivery),
                    const SizedBox(height: 14),
                    _PickupCard(delivery: delivery),
                  ] else ...[
                    _PickupCard(delivery: delivery),
                    const SizedBox(height: 14),
                    _DropoffCard(delivery: delivery),
                  ],

                  if (delivery.orderLines.isNotEmpty) ...[
                    const SizedBox(height: 14),
                    _Card(
                      title: l.order,
                      children: [
                        for (final line in delivery.orderLines)
                          DriverDetailRow(
                            icon: Icons.check_box_outline_blank,
                            label: '${line.quantity} × ${line.name}',
                            value: line.notes ?? l.noInstructions,
                          ),
                      ],
                    ),
                  ],

                  const SizedBox(height: 14),
                  _Card(
                    title: l.youEarn,
                    children: [
                      DriverDetailRow(
                        icon: Icons.payments_outlined,
                        label: l.onCompletion,
                        value: formatCdf(delivery.payoutCentimes),
                      ),
                    ],
                  ),

                  if (navigationTargetFor(delivery) != null) ...[
                    const SizedBox(height: 10),
                    _NavigationNote(delivery: delivery, navigation: navigation),
                  ],
                ],
                action: _stageAction(context, delivery, session),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The map for this delivery: the driver, the restaurant, the customer once
/// their address is released, and the leg being driven now.
class _DeliveryMap extends StatelessWidget {
  const _DeliveryMap({required this.delivery, required this.session, required this.padding});

  final ActiveDelivery delivery;
  final DriverSession session;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final me = session.location?.position;
    final pickup = delivery.pickup;
    final dropoff = delivery.dropoff;
    final target = navigationTargetFor(delivery);

    final markers = [
      if (pickup.lat != null && pickup.lng != null)
        DriverMapMarker(
          kind: DriverMapMarkerKind.restaurant,
          point: DriverMapPoint(pickup.lat!, pickup.lng!),
          label: '${l.restaurant}: ${pickup.title}',
        ),
      if (dropoff?.lat != null && dropoff?.lng != null)
        DriverMapMarker(
          kind: DriverMapMarkerKind.customer,
          point: DriverMapPoint(dropoff!.lat!, dropoff.lng!),
          label: '${l.customer}: ${dropoff.title}',
        ),
      if (me != null)
        DriverMapMarker(kind: DriverMapMarkerKind.driver, point: DriverMapPoint(me.lat, me.lng), label: l.mapYou),
    ];

    return DriverMap(
      markers: markers,
      leg: me == null || target == null
          ? null
          : (DriverMapPoint(me.lat, me.lng), DriverMapPoint(target.lat, target.lng)),
      padding: padding,
      emptyMessage: l.mapLocating,
    );
  }
}

/// A label floating on the map.
class _MapChip extends StatelessWidget {
  const _MapChip({super.key, required this.icon, required this.label});

  final IconData icon;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.pillRadius,
        boxShadow: DriverShadows.float,
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 18, color: TastyColors.brandInk),
          const SizedBox(width: 8),
          Flexible(
            child: Text(
              label,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(fontWeight: FontWeight.w800, color: TastyColors.brandInk),
            ),
          ),
        ],
      ),
    );
  }
}

/// The current step: where it sits among the six, and the server's own words
/// for it, large.
class _StageHeader extends StatelessWidget {
  const _StageHeader({required this.delivery});

  final ActiveDelivery delivery;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final step = deliveryStepFor(delivery.stage);
    const total = 6;

    return Column(
      key: const Key('delivery-step'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (step != null) ...[
          // Six bars, filled up to the current step.
          ExcludeSemantics(
            child: Row(
              children: [
                for (var i = 0; i < total; i++) ...[
                  if (i > 0) const SizedBox(width: 4),
                  Expanded(
                    child: Container(
                      height: 6,
                      decoration: BoxDecoration(
                        color: i < step.index
                            ? TastyColors.brandOrange
                            : i == step.index
                            ? TastyColors.brandInk
                            : TastyColors.surfaceContainerHigh,
                        borderRadius: TastyRadii.pillRadius,
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 8),
          Text(
            l.stepProgress(step.index + 1, total, step.label(l)),
            key: Key('delivery-step-${step.name}'),
            style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w700, color: TastyColors.onSurfaceVariant),
          ),
          const SizedBox(height: 4),
        ] else ...[
          Text(l.currentStep, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
          const SizedBox(height: 4),
        ],
        Semantics(
          header: true,
          liveRegion: true,
          child: Text(
            // The server's label, so the app and the operations console
            // describe the same delivery in the same words.
            delivery.stageLabel,
            style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w900, color: TastyColors.brandInk, height: 1.2),
          ),
        ),
      ],
    );
  }
}

/// Where the driver is going now, in one line under the step: the
/// restaurant until the order is collected, then the customer (whose
/// address only exists once the server has released it).
class _CurrentStop extends StatelessWidget {
  const _CurrentStop({required this.delivery});

  final ActiveDelivery delivery;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final toCustomer = delivery.stage.hasCustomerOrder;
    final dropoff = delivery.dropoff;
    final title = toCustomer ? (dropoff?.title ?? l.customer) : '${delivery.pickup.title} — ${delivery.pickup.subtitle}';
    final address = toCustomer ? dropoff?.address : delivery.pickup.address;
    final eta = toCustomer ? delivery.dropoffEtaAt : delivery.pickupEtaAt;

    return Container(
      key: const Key('delivery-current-stop'),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: TastyColors.surfaceContainerLow, borderRadius: TastyRadii.lgRadius),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 38,
            height: 38,
            decoration: BoxDecoration(
              color: toCustomer ? TastyColors.brandOrange : TastyColors.brandInk,
              shape: BoxShape.circle,
            ),
            child: Icon(
              toCustomer ? Icons.person_pin_circle : Icons.storefront,
              size: 21,
              color: toCustomer ? TastyColors.brandInk : Colors.white,
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16, height: 1.25)),
                if ((address ?? '').isNotEmpty)
                  Text(address!, style: const TextStyle(fontSize: 14, color: TastyColors.onSurfaceVariant, height: 1.3)),
              ],
            ),
          ),
          if (eta != null) ...[
            const SizedBox(width: 8),
            DriverChip(
              label: DeliveryScreen._formatTime(eta),
              background: TastyColors.surfaceContainerLowest,
              foreground: TastyColors.brandInk,
              icon: Icons.schedule,
            ),
          ],
        ],
      ),
    );
  }
}

/// The customer's note ("Blue gate, ask for the concierge"), on orange so it
/// is read before ringing the bell.
class _CustomerNote extends StatelessWidget {
  const _CustomerNote({required this.note});

  final String note;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Semantics(
      label: '${l.customerNote}: $note',
      excludeSemantics: true,
      child: Container(
        key: const Key('customer-note'),
        width: double.infinity,
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: TastyColors.brandOrangeSoft,
          borderRadius: TastyRadii.lgRadius,
          border: Border.all(color: TastyColors.brandOrange, width: 2),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Icon(Icons.sticky_note_2, color: TastyColors.onPrimaryFixedVariant),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    l.customerNote,
                    style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w900, color: TastyColors.onPrimaryFixedVariant),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    note,
                    style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700, color: TastyColors.brandInk, height: 1.35),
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

/// Navigate, Call and Help, side by side under the current step.
class _QuickActions extends StatelessWidget {
  const _QuickActions({required this.delivery, required this.session, required this.navigation});

  final ActiveDelivery delivery;
  final DriverSession session;
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final target = navigationTargetFor(delivery);

    // The number to call follows the stage, like navigation: the restaurant
    // until the order is collected, the customer afterwards. Both are the
    // numbers the server sends for this delivery (masked where masking is
    // on, DA-06); with none, there is no Call button.
    final toCustomer = delivery.stage.hasCustomerOrder;
    final number = toCustomer ? delivery.dropoff?.phone : delivery.pickup.phone;

    final actions = <Widget>[
      // No coordinates means nowhere to send anyone. A button that opens
      // Google Maps on nothing wastes a stop at the roadside.
      if (target != null)
        DriverQuickAction(
          key: const Key('delivery-navigate'),
          icon: Icons.navigation_outlined,
          label: l.navigate,
          tooltip: target.leg == NavigationLeg.toRestaurant ? l.openRestaurantInMaps : l.openCustomerInMaps,
          onPressed: () => openNavigation(context, navigation, delivery, NavigationApp.googleMaps),
        ),
      // The customer: inside the app by default, over the internet, with no
      // number exchanged; the phone call is offered if that call cannot be
      // made (docs/ops/in-app-calls.md). The restaurant: by phone.
      if (toCustomer && DriverCalls.current != null)
        DriverQuickAction(
          key: const Key('call-customer'),
          icon: Icons.call,
          label: l.call,
          tooltip: l.callCustomerInApp,
          onPressed: () => DriverCalls.current!.callCustomer(delivery.id, phoneNumber: number),
        )
      // Before the pickup: the restaurant, in the app too (its branch rings
      // in the portal), with its number offered if the call cannot be made.
      else if (!toCustomer && DriverCalls.current != null)
        DriverQuickAction(
          key: const Key('call-restaurant'),
          icon: Icons.call,
          label: l.call,
          tooltip: l.callRestaurantInApp,
          onPressed: () => DriverCalls.current!.callRestaurant(delivery.id, phoneNumber: number),
        )
      else if ((number ?? '').isNotEmpty)
        DriverQuickAction(
          key: Key(toCustomer ? 'call-customer' : 'call-restaurant'),
          icon: Icons.call,
          label: l.call,
          tooltip: toCustomer ? l.callCustomer : l.callRestaurant,
          onPressed: () => callNumber(context, number!),
        ),
      // Before the pickup: messages with the restaurant (either side writes
      // first). Beside it, never instead of it: the customer's messages.
      if (!toCustomer)
        DriverQuickAction(
          key: const Key('restaurant-chat'),
          icon: Icons.storefront_outlined,
          label: l.chatMessage,
          tooltip: l.chatWithRestaurant,
          onPressed: () async {
            await Navigator.of(context).push(
              MaterialPageRoute<void>(builder: (_) => DeliveryChatScreen(deliveryId: delivery.id, withRestaurant: true)),
            );
            unawaited(session.refreshFromPush());
          },
        ),
      // Messages with the customer, beside the call (package "After
      // ordering"), with the number unread, before and after the pickup,
      // while the server allows it.
      if (delivery.chatAvailable)
        DriverQuickAction(
          key: const Key('delivery-chat'),
          icon: Icons.chat_bubble_outline,
          label: l.chatMessage,
          tooltip: delivery.chatUnread > 0 ? l.chatUnreadTooltip(delivery.chatUnread) : l.chatWithCustomer,
          badge: delivery.chatUnread,
          onPressed: () async {
            await Navigator.of(context).push(
              MaterialPageRoute<void>(builder: (_) => DeliveryChatScreen(deliveryId: delivery.id)),
            );
            unawaited(session.refreshFromPush());
          },
        )
      // A message, for "I am outside" without a call. When in-app chat is not
      // available, this opens the phone's own messages app with a ready
      // sentence. Only with a number to write to.
      else if (toCustomer && (number ?? '').isNotEmpty)
        DriverQuickAction(
          key: const Key('message-customer'),
          icon: Icons.chat_bubble_outline,
          label: l.message,
          tooltip: l.messageCustomer,
          onPressed: () => showQuickMessages(context, number: number!, toCustomer: true),
        ),
      DriverQuickAction(
        key: const Key('delivery-help'),
        icon: Icons.support_agent,
        label: l.help,
        tooltip: l.helpTitle,
        onPressed: () => showDeliveryHelpSheet(context, session),
      ),
    ];

    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final (index, action) in actions.indexed) ...[
          if (index > 0) const SizedBox(width: 8),
          Expanded(child: action),
        ],
      ],
    );
  }
}

/// Hand the driving to Google Maps or Waze, and say what failed if the phone
/// could not open it. A silent button leaves a driver tapping it in traffic.
Future<void> openNavigation(
  BuildContext context,
  NavigationHandoff navigation,
  ActiveDelivery delivery,
  NavigationApp app,
) async {
  final l = AppLocalizations.of(context);
  final messenger = ScaffoldMessenger.maybeOf(context);
  final result = await navigation.start(delivery, app: app);

  if (result.opened || messenger == null) return;

  messenger.showSnackBar(
    SnackBar(
      content: Text(
        result.outcome == NavigationHandoffOutcome.noDestination
            ? l.noMapLocation
            : app == NavigationApp.waze
            ? l.wazeCouldNotOpen
            : l.mapsCouldNotOpen,
      ),
    ),
  );
}

/// The restaurant block.
class _PickupCard extends StatelessWidget {
  const _PickupCard({required this.delivery});

  final ActiveDelivery delivery;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return _Card(
      title: l.pickUp,
      children: [
        if (delivery.pickupCode != null)
          KeyedSubtree(
            key: const Key('pickup-code'),
            child: Container(
              width: double.infinity,
              margin: const EdgeInsets.only(bottom: 10),
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
              decoration: BoxDecoration(
                color: TastyColors.brandOrangeSoft,
                borderRadius: BorderRadius.circular(14),
              ),
              child: Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(l.pickupCodeTitle, style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w700)),
                        const SizedBox(height: 2),
                        Text(l.pickupCodeHint, style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant)),
                      ],
                    ),
                  ),
                  Text(
                    delivery.pickupCode!,
                    style: const TextStyle(fontSize: 26, fontWeight: FontWeight.w800, letterSpacing: 4, fontFeatures: [FontFeature.tabularFigures()]),
                  ),
                ],
              ),
            ),
          ),
        DriverDetailRow(
          icon: Icons.storefront_outlined,
          label: l.restaurant,
          value: '${delivery.pickup.title} — ${delivery.pickup.subtitle}',
        ),
        if (delivery.pickup.address != null)
          DriverDetailRow(icon: Icons.place_outlined, label: l.address, value: delivery.pickup.address!),
        if (delivery.pickupEtaAt != null) ...[
          DriverDetailRow(
            icon: Icons.schedule,
            label: l.estimatedArrival,
            value: DeliveryScreen._formatTime(delivery.pickupEtaAt!),
          ),
          const SizedBox(height: 4),
          const SimulatedEstimateNote(),
        ],
      ],
    );
  }
}

/// The customer block.
///
/// Before pickup the backend sends only an area, so that is all there is to
/// show. After pickup it sends the address, and the app shows it. The rule is
/// enforced on the server; this simply renders whichever shape arrived.
class _DropoffCard extends StatelessWidget {
  const _DropoffCard({required this.delivery});

  final ActiveDelivery delivery;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final dropoff = delivery.dropoff;

    if (dropoff == null) {
      return _Card(
        title: l.deliverTo,
        children: [
          DriverDetailRow(
            icon: Icons.map_outlined,
            label: l.area,
            value: delivery.dropoffArea ?? l.customerAddress,
          ),
          const SizedBox(height: 6),
          Text(
            l.fullAddressLater,
            style: TextStyle(fontSize: 12, color: TastyColors.brandMute, height: 1.35),
          ),
        ],
      );
    }

    return _Card(
      title: l.deliverTo,
      children: [
        DriverDetailRow(icon: Icons.person_outline, label: l.customer, value: dropoff.title),
        // What to collect at the door (audit G-109).
        if (delivery.cashToCollectCentimes > 0)
          DriverDetailRow(
            key: const Key('cash-to-collect'),
            icon: Icons.payments_outlined,
            label: l.cashToCollect,
            // In the order's own currency, tip included (tracker #54).
            value: delivery.tipCentimes > 0
                ? '${formatMoney(delivery.cashToCollectCentimes, delivery.currency)} (${l.tipInCashToCollect(formatMoney(delivery.tipCentimes, delivery.currency))})'
                : formatMoney(delivery.cashToCollectCentimes, delivery.currency),
          ),
        // The customer's tip, all of it the driver's (tracker #54); in the
        // cash above when it is collected at the door.
        if (delivery.tipCentimes > 0)
          DriverDetailRow(
            key: const Key('tip-from-customer'),
            icon: Icons.volunteer_activism_outlined,
            label: l.tipFromCustomer,
            value: formatMoney(delivery.tipCentimes, delivery.currency),
          ),
        DriverDetailRow(icon: Icons.place_outlined, label: l.address, value: dropoff.address ?? ''),
        // The customer's note is not repeated here: it is highlighted at the
        // top of the sheet (_CustomerNote).
        if (delivery.dropoffEtaAt != null) ...[
          DriverDetailRow(
            icon: Icons.schedule,
            label: l.estimatedArrival,
            value: DeliveryScreen._formatTime(delivery.dropoffEtaAt!),
          ),
          const SizedBox(height: 4),
          const SimulatedEstimateNote(),
        ],
      ],
    );
  }
}

/// The single action for this stage, pinned at the bottom of the sheet.
///
/// Handover is the exception that proves the rule: at `arrived` the action
/// opens the code sheet rather than advancing anything, because only a
/// verified customer code can complete a delivery. There is no button
/// anywhere that marks one delivered. A step that cannot be taken back is a
/// swipe rather than a tap.
///
/// Null when there is nothing to do here: something is waiting for a signal,
/// or the delivery is over.
Widget? _stageAction(BuildContext context, ActiveDelivery delivery, DriverSession session) {
  final l = AppLocalizations.of(context);
  final stage = delivery.stage;
  final next = delivery.nextStage;
  final label = delivery.primaryAction;

  Widget? action;

  /*
   * Something is waiting for a signal (audit DA-17). The stage shown is
   * still the server's, so its button would repeat what is already
   * waiting. The one step the app can offer is the customer's code after a
   * waiting "arrived": at the door, the code is what comes next, and it
   * waits in line behind the arrival.
   */
  final waiting = session.pendingActionsFor(delivery.id);
  final codeWaiting = waiting.any((a) => a.kind == PendingActionKind.handover);
  final advances = waiting.where((a) => a.kind == PendingActionKind.advance).toList();
  final expected = advances.isEmpty ? stage : (advances.last.toStage ?? stage);
  final atDoor = expected == DeliveryStage.arrived || expected == DeliveryStage.handover;

  if (codeWaiting || (advances.isNotEmpty && !atDoor)) {
    action = null;
  } else if (atDoor) {
    action = DriverPrimaryAction(
      key: const Key('delivery-handover'),
      label: l.enterCustomerCode,
      icon: Icons.pin_outlined,
      large: true,
      busy: session.isBusy,
      onPressed: delivery.handover.locked || session.isBusy
          ? null
          : () => showHandoverSheet(context, session),
    );
  } else if (label != null && next != null && needsSwipeToConfirm(next)) {
    action = SwipeToConfirm(
      key: const Key('delivery-advance'),
      label: label,
      busy: session.isBusy,
      onConfirmed: session.isBusy ? null : () => session.advance(next),
    );
  } else if (label != null && next != null) {
    action = DriverPrimaryAction(
      key: const Key('delivery-advance'),
      label: label,
      large: true,
      busy: session.isBusy,
      onPressed: session.isBusy ? null : () => session.advance(next),
    );
  }

  if (action == null) return null;

  return Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      if (delivery.handover.locked) ...[
        DriverBanner(message: l.verificationLocked, tone: BannerTone.error),
        const SizedBox(height: 10),
      ],
      action,
    ],
  );
}

class _Card extends StatelessWidget {
  const _Card({required this.title, required this.children});

  final String title;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Semantics(
            header: true,
            child: Text(
              title,
              style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w700, letterSpacing: 0.3),
            ),
          ),
          const SizedBox(height: 6),
          ...children,
        ],
      ),
    );
  }
}

/// What leaving for another app means, and Waze for drivers who prefer it.
///
/// The destination follows the stage: the restaurant until the order is
/// collected, the customer afterwards. Both come from [navigationTargetFor],
/// so no button can point at an address the backend has not released.
class _NavigationNote extends StatelessWidget {
  const _NavigationNote({required this.delivery, required this.navigation});

  final ActiveDelivery delivery;
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DriverSecondaryAction(
          key: const Key('delivery-navigate-waze'),
          label: l.openInWaze,
          onPressed: () => openNavigation(context, navigation, delivery, NavigationApp.waze),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 0, 4, 6),
          child: Text(
            l.navigationLimitation,
            textAlign: TextAlign.center,
            style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant, height: 1.35),
          ),
        ),
      ],
    );
  }
}

/// Actions taken with no signal, in the order they will be sent (DA-17).
class _PendingActionsCard extends StatelessWidget {
  const _PendingActionsCard({required this.session, required this.actions});

  final DriverSession session;
  final List<PendingAction> actions;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    String describe(PendingAction action) => switch (action.kind) {
      PendingActionKind.advance => action.label ?? l.pendingStage,
      PendingActionKind.handover => l.pendingHandover,
      PendingActionKind.help => l.pendingHelp,
    };

    return Semantics(
      liveRegion: true,
      child: Container(
        key: const Key('delivery-pending'),
        width: double.infinity,
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: TastyColors.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: TastyColors.brandLine),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const Icon(Icons.cloud_upload_outlined, size: 20),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    session.isSendingPending ? l.pendingSending : l.pendingTitle,
                    style: const TextStyle(fontWeight: FontWeight.w700),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            for (final (index, action) in actions.indexed)
              Padding(
                padding: const EdgeInsets.only(bottom: 4),
                child: Text('${index + 1}. ${describe(action)}'),
              ),
            const SizedBox(height: 6),
            Text(l.pendingExplain, style: TextStyle(fontSize: 13, color: TastyColors.brandMute, height: 1.4)),
            const SizedBox(height: 10),
            DriverSecondaryAction(
              key: const Key('delivery-pending-retry'),
              label: l.pendingSendNow,
              onPressed: session.isSendingPending ? null : () => session.sendPendingActions(),
            ),
          ],
        ),
      ),
    );
  }
}

/// Ready sentences for the restaurant or the customer, each opening the
/// phone's messages app with it filled in, and a blank one to write freely.
Future<void> showQuickMessages(BuildContext context, {required String number, required bool toCustomer}) {
  final l = AppLocalizations.of(context);
  final messages = toCustomer
      ? [l.quickMsgOnWayToCustomer, l.quickMsgOutside, l.quickMsgCannotFind]
      : [l.quickMsgOnWayToRestaurant, l.quickMsgAtRestaurant];

  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    // Grows with the sentences and scrolls on a small screen or large text,
    // as the other delivery sheets do.
    isScrollControlled: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    builder: (sheetContext) => SafeArea(
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 0, DriverMetrics.pagePadding, 16),
        child: Column(
          key: const Key('quick-messages'),
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(l.quickMessagesTitle, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900)),
            const SizedBox(height: 4),
            Text(l.quickMessagesBody, style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.4)),
            const SizedBox(height: 12),
            for (final (index, text) in [...messages, ''].indexed)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: DriverTaskRow(
                  actionKey: Key('quick-message-$index'),
                  icon: text.isEmpty ? Icons.edit_outlined : Icons.chat_bubble_outline,
                  title: text.isEmpty ? l.writeOwnMessage : text,
                  tone: TaskTone.info,
                  onTap: () {
                    Navigator.of(sheetContext).pop();
                    messageNumber(context, number, text);
                  },
                ),
              ),
          ],
        ),
      ),
    ),
  );
}
