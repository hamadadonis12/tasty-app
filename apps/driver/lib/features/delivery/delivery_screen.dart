import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../services/navigation_handoff.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_ui.dart';
import '../handover/handover_sheet.dart';
import '../session/driver_session.dart';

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
  });

  final ActiveDelivery delivery;

  /// Injectable so a test can check which coordinates are handed over without
  /// a platform channel to open them with.
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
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
            delivery.orderReference ?? 'Delivery',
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
                      const DriverBanner(
                        message:
                            'You are offline. Your delivery is safe — we will refresh it '
                            'from the server when you reconnect.',
                        tone: BannerTone.warning,
                      ),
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

                    _StageHeader(delivery: delivery),
                    const SizedBox(height: 18),

                    _Card(
                      title: 'Pick up',
                      children: [
                        DriverDetailRow(
                          icon: Icons.storefront_outlined,
                          label: 'Restaurant',
                          value: '${delivery.pickup.title} — ${delivery.pickup.subtitle}',
                        ),
                        if (delivery.pickup.address != null)
                          DriverDetailRow(
                            icon: Icons.place_outlined,
                            label: 'Address',
                            value: delivery.pickup.address!,
                          ),
                        if (delivery.pickupEtaAt != null) ...[
                          DriverDetailRow(
                            icon: Icons.schedule,
                            label: 'Estimated arrival',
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
                        title: 'Order',
                        children: [
                          for (final line in delivery.orderLines)
                            DriverDetailRow(
                              icon: Icons.check_box_outline_blank,
                              label: '${line.quantity} × ${line.name}',
                              value: line.notes ?? 'No special instructions',
                            ),
                        ],
                      ),
                    ],

                    const SizedBox(height: 14),
                    _Card(
                      title: 'You earn',
                      children: [
                        DriverDetailRow(
                          icon: Icons.payments_outlined,
                          label: 'On completion',
                          value: formatCdf(delivery.payoutCentimes),
                        ),
                      ],
                    ),
                  ],
                ),
              ),

              _StageAction(
                delivery: delivery,
                session: session,
                navigation: navigation,
              ),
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
            const Text(
              'Current step',
              style: TextStyle(fontSize: 12, color: TastyColors.brandMuteSoft),
            ),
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
    final dropoff = delivery.dropoff;

    if (dropoff == null) {
      return _Card(
        title: 'Deliver to',
        children: [
          DriverDetailRow(
            icon: Icons.map_outlined,
            label: 'Area',
            value: delivery.dropoffArea ?? 'Customer address',
          ),
          const SizedBox(height: 6),
          const Text(
            'The full address appears once you have collected the order.',
            style: TextStyle(fontSize: 12, color: TastyColors.brandMute, height: 1.35),
          ),
        ],
      );
    }

    return _Card(
      title: 'Deliver to',
      children: [
        DriverDetailRow(icon: Icons.person_outline, label: 'Customer', value: dropoff.title),
        DriverDetailRow(icon: Icons.place_outlined, label: 'Address', value: dropoff.address ?? ''),
        if (dropoff.instructions != null && dropoff.instructions!.isNotEmpty)
          DriverDetailRow(
            icon: Icons.sticky_note_2_outlined,
            label: 'Instructions',
            value: dropoff.instructions!,
          ),
        if (delivery.dropoffEtaAt != null) ...[
          DriverDetailRow(
            icon: Icons.schedule,
            label: 'Estimated arrival',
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
  const _StageAction({
    required this.delivery,
    required this.session,
    required this.navigation,
  });

  final ActiveDelivery delivery;
  final DriverSession session;
  final NavigationHandoff navigation;

  @override
  Widget build(BuildContext context) {
    final stage = delivery.stage;
    final next = delivery.nextStage;
    final label = delivery.primaryAction;

    Widget? action;

    if (stage == DeliveryStage.arrived || stage == DeliveryStage.handover) {
      action = DriverPrimaryAction(
        key: const Key('delivery-handover'),
        label: 'Enter the customer code',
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
            const DriverBanner(
              message:
                  'Verification is locked after too many incorrect codes. '
                  'Contact TastyLife operations to continue.',
              tone: BannerTone.error,
            ),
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
          label: isPickup
              ? 'Open the restaurant in Google Maps'
              : 'Open the customer in Google Maps',
          onPressed: () => _open(context),
        ),
        const Padding(
          padding: EdgeInsets.fromLTRB(4, 0, 4, 2),
          child: Text(
            NavigationHandoff.backgroundLimitation,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 11,
              color: TastyColors.brandMute,
              height: 1.35,
            ),
          ),
        ),
      ],
    );
  }

  Future<void> _open(BuildContext context) async {
    final messenger = ScaffoldMessenger.maybeOf(context);
    final result = await navigation.start(delivery);

    if (result.opened || messenger == null) return;

    // Say what failed. A silent button leaves a driver tapping it in traffic.
    messenger.showSnackBar(
      SnackBar(
        content: Text(
          result.outcome == NavigationHandoffOutcome.noDestination
              ? 'There is no map location for this stop yet.'
              : 'Google Maps could not be opened on this phone.',
        ),
      ),
    );
  }
}
