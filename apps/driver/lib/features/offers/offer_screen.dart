import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// A pending offer.
///
/// The countdown runs from the server's absolute deadline. Nothing here can
/// move it: when it reaches zero the card asks the session to drop the offer,
/// and the session asks the server what is true now.
///
/// The customer's exact address is absent because the backend has not sent it
/// - it releases that only once the driver is carrying the order, so a driver
/// who merely declines never learns where someone lives.
class OfferScreen extends StatelessWidget {
  const OfferScreen({super.key, required this.offer});

  final DispatchOffer offer;

  @override
  Widget build(BuildContext context) {
    final session = context.watch<DriverSession>();

    return Scaffold(
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: ListView(
                padding: const EdgeInsets.all(DriverMetrics.pagePadding),
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Semantics(
                          header: true,
                          child: const Text(
                            'New order',
                            style: TextStyle(fontSize: 26, fontWeight: FontWeight.w800),
                          ),
                        ),
                      ),
                      OfferCountdown(
                        key: const Key('offer-countdown'),
                        expiresAt: offer.expiresAt,
                        onExpired: session.dropExpiredOffers,
                      ),
                    ],
                  ),
                  const SizedBox(height: 18),

                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(18),
                    decoration: BoxDecoration(
                      color: TastyColors.brandOrangeTint,
                      borderRadius: TastyRadii.cardRadius,
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'You earn',
                          style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          formatCdf(offer.payoutCentimes),
                          style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w800),
                        ),
                      ],
                    ),
                  ),

                  const SizedBox(height: 20),
                  _Section(
                    title: 'Pick up',
                    children: [
                      DriverDetailRow(
                        icon: Icons.storefront_outlined,
                        label: 'Restaurant',
                        value: '${offer.pickup.restaurant} — ${offer.pickup.branch}',
                      ),
                      DriverDetailRow(
                        icon: Icons.place_outlined,
                        label: 'Address',
                        value: offer.pickup.address,
                      ),
                      if (offer.pickup.preparationMinutes != null)
                        DriverDetailRow(
                          icon: Icons.timer_outlined,
                          label: 'Kitchen needs about',
                          value: '${offer.pickup.preparationMinutes} min',
                        ),
                    ],
                  ),

                  const SizedBox(height: 16),
                  _Section(
                    title: 'Deliver to',
                    children: [
                      DriverDetailRow(
                        icon: Icons.map_outlined,
                        label: 'Area',
                        value: offer.dropoffArea,
                      ),
                      if (offer.dropoffGridDistance != null)
                        DriverDetailRow(
                          icon: Icons.straighten,
                          label: 'Distance from the restaurant',
                          value: '${offer.dropoffGridDistance} zones',
                        ),
                      const SizedBox(height: 6),
                      const SimulatedEstimateNote(
                        detail:
                            'Distance and times are estimated from zones, not road routing. '
                            'The full address appears once you collect the order.',
                      ),
                    ],
                  ),

                  if (offer.itemCount != null) ...[
                    const SizedBox(height: 16),
                    _Section(
                      title: 'Order',
                      children: [
                        DriverDetailRow(
                          icon: Icons.shopping_bag_outlined,
                          label: 'Items',
                          value: '${offer.itemCount}',
                        ),
                        if (offer.orderReference != null)
                          DriverDetailRow(
                            icon: Icons.tag,
                            label: 'Reference',
                            value: offer.orderReference!,
                          ),
                      ],
                    ),
                  ],
                ],
              ),
            ),

            // Pinned, so accepting never requires scrolling - at any text
            // scale, on any phone.
            Container(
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
                  DriverPrimaryAction(
                    key: const Key('offer-accept'),
                    label: 'Accept order',
                    busy: session.isBusy,
                    // Disabled while a request is in flight, which is what
                    // stops a double tap becoming two requests. The
                    // idempotency key covers the retry that still gets through.
                    onPressed: session.isBusy ? null : () => session.acceptOffer(offer),
                  ),
                  const SizedBox(height: 4),
                  DriverSecondaryAction(
                    key: const Key('offer-decline'),
                    label: 'Decline',
                    onPressed: session.isBusy ? null : () => session.declineOffer(offer),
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

class _Section extends StatelessWidget {
  const _Section({required this.title, required this.children});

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
