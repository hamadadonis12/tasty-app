import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../domain/models/pending_action.dart';
import '../../services/navigation_handoff.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_ui.dart';
import '../handover/handover_sheet.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';

/// The active delivery.
///
/// The stage, its label and the single action all come from the server. This
/// screen chooses a layout for them and nothing else - there is no local
/// notion of "what comes next" that could disagree with the backend after a
/// cancellation or a reassignment.
class DeliveryScreen extends StatelessWidget {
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

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    // Navigation sits beside the address it opens, inside the scrolling list:
    // the restaurant until the order is collected, the customer afterwards.
    // The pinned bar below keeps its single stage action, and stays a fixed
    // height however large the driver has set their text.
    final leg = navigationTargetFor(delivery)?.leg;

    return PopScope(
      // Back must not drop a driver out of an active delivery mid-write.
      canPop: false,
      child: Scaffold(
        backgroundColor: TastyColors.paper,
        appBar: AppBar(
          backgroundColor: TastyColors.paper,
          elevation: 0,
          automaticallyImplyLeading: false,
          title: Text(
            delivery.orderReference ?? l.delivery,
            style: const TextStyle(fontWeight: FontWeight.w700),
          ),
        ),
        body: SafeArea(
          child: Column(
            children: [
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.all(DriverMetrics.pagePadding),
                  children: [
                    if (session.syncStatus == SyncStatus.retrying ||
                        session.syncStatus == SyncStatus.offline) ...[
                      DriverBanner(message: l.offlineDeliverySafe, tone: BannerTone.warning),
                      const SizedBox(height: 14),
                    ],

                    if (session.banner != null) ...[
                      DriverBanner(
                        message: session.banner!,
                        tone: BannerTone.error,
                        onDismiss: session.clearBanner,
                      ),
                      const SizedBox(height: 14),
                    ],

                    // What was tapped with no signal, waiting to be sent (DA-17).
                    if (session.pendingActionsFor(delivery.id).isNotEmpty) ...[
                      _PendingActionsCard(session: session, actions: session.pendingActionsFor(delivery.id)),
                      const SizedBox(height: 14),
                    ],

                    _StageHeader(delivery: delivery),
                    const SizedBox(height: 18),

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

                    _Card(
                      title: l.pickUp,
                      children: [
                        DriverDetailRow(
                          icon: Icons.storefront_outlined,
                          label: l.restaurant,
                          value: '${delivery.pickup.title} — ${delivery.pickup.subtitle}',
                        ),
                        if (delivery.pickup.address != null)
                          DriverDetailRow(
                            icon: Icons.place_outlined,
                            label: l.address,
                            value: delivery.pickup.address!,
                          ),
                        // The number was always sent and never shown (DA-06).
                        if ((delivery.pickup.phone ?? '').isNotEmpty)
                          DriverCallButton(
                            key: const Key('call-restaurant'),
                            label: l.callRestaurant,
                            number: delivery.pickup.phone!,
                          ),
                        if (delivery.pickupEtaAt != null) ...[
                          DriverDetailRow(
                            icon: Icons.schedule,
                            label: l.estimatedArrival,
                            value: _formatTime(delivery.pickupEtaAt!),
                          ),
                          const SizedBox(height: 4),
                          const SimulatedEstimateNote(),
                        ],
                      ],
                    ),

                    if (leg == NavigationLeg.toRestaurant) ...[
                      const SizedBox(height: 10),
                      _NavigateAction(delivery: delivery, navigation: navigation),
                    ],

                    const SizedBox(height: 14),
                    _DropoffCard(delivery: delivery),

                    if (leg == NavigationLeg.toCustomer) ...[
                      const SizedBox(height: 10),
                      _NavigateAction(delivery: delivery, navigation: navigation),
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
                  ],
                ),
              ),

              _StageAction(delivery: delivery, session: session, navigation: navigation),
            ],
          ),
        ),
      ),
    );
  }

  static String _formatTime(DateTime value) {
    final local = value.toLocal();
    final hour = local.hour.toString().padLeft(2, '0');
    final minute = local.minute.toString().padLeft(2, '0');
    return '$hour:$minute';
  }
}

class _StageHeader extends StatelessWidget {
  const _StageHeader({required this.delivery});

  final ActiveDelivery delivery;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Semantics(
      header: true,
      liveRegion: true,
      child: Container(
        width: double.infinity,
        padding: const EdgeInsets.all(18),
        decoration: BoxDecoration(color: TastyColors.brandInk, borderRadius: TastyRadii.cardRadius),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(l.currentStep, style: TextStyle(fontSize: 12, color: TastyColors.brandMuteSoft)),
            const SizedBox(height: 6),
            Text(
              // The server's label, so the app and the operations console
              // describe the same delivery in the same words.
              delivery.stageLabel,
              style: const TextStyle(
                fontSize: 22,
                fontWeight: FontWeight.w800,
                color: Colors.white,
                height: 1.25,
              ),
            ),
          ],
        ),
      ),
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
        // Shown once number masking gives a number to call (DA-06).
        if ((dropoff.phone ?? '').isNotEmpty)
          DriverCallButton(key: const Key('call-customer'), label: l.callCustomer, number: dropoff.phone!),
        if (dropoff.instructions != null && dropoff.instructions!.isNotEmpty)
          DriverDetailRow(
            icon: Icons.sticky_note_2_outlined,
            label: l.instructions,
            value: dropoff.instructions!,
          ),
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

/// The single action for this stage.
///
/// Handover is the exception that proves the rule: at `arrived` the action
/// opens the code sheet rather than advancing anything, because only a
/// verified customer code can complete a delivery. There is no button
/// anywhere that marks one delivered.
class _StageAction extends StatelessWidget {
  const _StageAction({required this.delivery, required this.session, required this.navigation});

  final ActiveDelivery delivery;
  final DriverSession session;
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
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
        busy: session.isBusy,
        onPressed: delivery.handover.locked || session.isBusy
            ? null
            : () => showHandoverSheet(context, session),
      );
    } else if (label != null && next != null) {
      action = DriverPrimaryAction(
        key: const Key('delivery-advance'),
        label: label,
        busy: session.isBusy,
        onPressed: session.isBusy ? null : () => session.advance(next),
      );
    }

    if (action == null) return const SizedBox.shrink();

    return Container(
      padding: EdgeInsets.fromLTRB(
        DriverMetrics.pagePadding,
        12,
        DriverMetrics.pagePadding,
        MediaQuery.paddingOf(context).bottom + 12,
      ),
      decoration: const BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        border: Border(top: BorderSide(color: TastyColors.brandLine)),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (delivery.handover.locked) ...[
            DriverBanner(message: l.verificationLocked, tone: BannerTone.error),
            const SizedBox(height: 10),
          ],
          action,
        ],
      ),
    );
  }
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

/// Handing the driving over, without handing the delivery over.
///
/// The destination follows the stage: the restaurant until the order is
/// collected, the customer afterwards. Both come from [navigationTargetFor],
/// so this button cannot point at an address the backend has not released.
class _NavigateAction extends StatelessWidget {
  const _NavigateAction({required this.delivery, required this.navigation});

  final ActiveDelivery delivery;
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final target = navigationTargetFor(delivery);

    // No coordinates means nowhere to send anyone. A button that opens Google
    // Maps on nothing wastes a stop at the roadside.
    if (target == null) return const SizedBox.shrink();

    final isPickup = target.leg == NavigationLeg.toRestaurant;

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const SizedBox(height: 4),
        DriverSecondaryAction(
          key: const Key('delivery-navigate'),
          label: isPickup ? l.openRestaurantInMaps : l.openCustomerInMaps,
          onPressed: () => _open(context),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 0, 4, 2),
          child: Text(
            AppLocalizations.of(context).navigationLimitation,
            textAlign: TextAlign.center,
            style: const TextStyle(fontSize: 11, color: TastyColors.brandMute, height: 1.35),
          ),
        ),
      ],
    );
  }

  Future<void> _open(BuildContext context) async {
    final l = AppLocalizations.of(context);
    final messenger = ScaffoldMessenger.maybeOf(context);
    final result = await navigation.start(delivery);

    if (result.opened || messenger == null) return;

    // Say what failed. A silent button leaves a driver tapping it in traffic.
    messenger.showSnackBar(
      SnackBar(
        content: Text(
          result.outcome == NavigationHandoffOutcome.noDestination
              ? l.noMapLocation
              : l.mapsCouldNotOpen,
        ),
      ),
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
