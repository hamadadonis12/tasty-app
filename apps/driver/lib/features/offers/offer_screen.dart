import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../ui/driver_map.dart';
import '../../ui/driver_ui.dart';
import '../../ui/map_sheet.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';
import 'offer_alert.dart';

/// A pending offer: a card that slides up over the map.
///
/// The map shows the driver and the restaurant with a straight line between
/// them. The card says what the job pays, where the food is and how far, the
/// customer's area, and how long is left to answer, with a big Accept and a
/// smaller Decline pinned at the bottom.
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
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final size = MediaQuery.sizeOf(context);
    final me = session.location?.position;
    final pickup = offer.pickup;
    final restaurant = pickup.lat != null && pickup.lng != null ? DriverMapPoint(pickup.lat!, pickup.lng!) : null;
    final here = me == null ? null : DriverMapPoint(me.lat, me.lng);

    return OfferAlert(
      offerId: offer.id,
      child: Scaffold(
        backgroundColor: TastyColors.surfaceContainer,
        body: Stack(
          children: [
            Positioned.fill(
              child: DriverMap(
                markers: [
                  if (restaurant != null)
                    DriverMapMarker(
                      kind: DriverMapMarkerKind.restaurant,
                      point: restaurant,
                      label: '${l.restaurant}: ${pickup.restaurant}',
                    ),
                  if (here != null) DriverMapMarker(kind: DriverMapMarkerKind.driver, point: here, label: l.mapYou),
                ],
                leg: here != null && restaurant != null ? (here, restaurant) : null,
                padding: EdgeInsets.only(top: MediaQuery.paddingOf(context).top + 16, bottom: size.height * 0.6),
              ),
            ),
            Align(
              alignment: Alignment.bottomCenter,
              child: _SlideUp(
                child: DriverMapSheet(
                  key: const Key('offer-card'),
                  expanded: true,
                  onExpandedChanged: null,
                  maxHeightFraction: 0.9,
                  summary: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Semantics(
                                header: true,
                                child: Text(l.newOrder, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
                              ),
                              const SizedBox(height: 2),
                              Text(
                                l.youEarn,
                                style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: TastyColors.onSurfaceVariant),
                              ),
                              Text(
                                formatCdf(offer.payoutCentimes),
                                key: const Key('offer-payout'),
                                style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w900, height: 1.15),
                              ),
                            ],
                          ),
                        ),
                        const SizedBox(width: 12),
                        OfferCountdown(
                          key: const Key('offer-countdown'),
                          expiresAt: offer.expiresAt,
                          onExpired: session.dropExpiredOffers,
                          ring: true,
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),

                    // A second order for this trip (grouped deliveries, G-124).
                    if (offer.isGrouped) ...[
                      DriverBanner(
                        key: const Key('offer-grouped'),
                        message: offer.groupExtraMinutes == null
                            ? l.groupedOfferPlain(offer.groupedWithReference ?? '')
                            : l.groupedOffer(offer.groupedWithReference ?? '', offer.groupExtraMinutes!),
                        tone: BannerTone.info,
                      ),
                      const SizedBox(height: 14),
                    ],

                    _Route(offer: offer, here: here, restaurant: restaurant),
                    const SizedBox(height: 10),
                    SimulatedEstimateNote(detail: l.offerEstimateNote),

                    if (offer.itemCount != null) ...[
                      const SizedBox(height: 10),
                      _Section(
                        title: l.order,
                        children: [
                          DriverDetailRow(icon: Icons.shopping_bag_outlined, label: l.items, value: '${offer.itemCount}'),
                          if (offer.orderReference != null)
                            DriverDetailRow(icon: Icons.tag, label: l.reference, value: offer.orderReference!),
                        ],
                      ),
                    ],
                  ],
                  // Pinned, so accepting never requires scrolling - at any
                  // text scale, on any phone.
                  action: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      DriverPrimaryAction(
                        key: const Key('offer-accept'),
                        label: l.acceptOrder,
                        icon: Icons.check_circle,
                        large: true,
                        busy: session.isBusy,
                        // Disabled while a request is in flight, which is what
                        // stops a double tap becoming two requests. The
                        // idempotency key covers the retry that still gets through.
                        onPressed: session.isBusy ? null : () => session.acceptOffer(offer),
                      ),
                      const SizedBox(height: 4),
                      DriverSecondaryAction(
                        key: const Key('offer-decline'),
                        label: l.decline,
                        onPressed: session.isBusy ? null : () => session.declineOffer(offer),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Restaurant, then customer: the trip at a glance.
class _Route extends StatelessWidget {
  const _Route({required this.offer, required this.here, required this.restaurant});

  final DispatchOffer offer;
  final DriverMapPoint? here;
  final DriverMapPoint? restaurant;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final pickup = offer.pickup;
    final here = this.here;
    final restaurant = this.restaurant;
    // As the crow flies, and said so: the road is longer.
    final distance = here == null || restaurant == null
        ? null
        : formatDistance(straightLineMetres(here, restaurant), decimalSeparator: decimalSeparatorFor(context));

    return Container(
      key: const Key('offer-route'),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: TastyColors.brandOrangeTint,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandInk, width: 1.5),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _Stop(
            icon: Icons.storefront,
            caption: l.pickUp,
            title: '${pickup.restaurant} — ${pickup.branch}',
            lines: [
              if (pickup.address.isNotEmpty) pickup.address,
              if (distance != null) l.offerPickupDistance(distance),
              if (pickup.preparationMinutes != null) '${l.kitchenNeedsAbout} ${l.minutes(pickup.preparationMinutes!)}',
            ],
          ),
          // The line joining the two stops.
          const Align(
            alignment: Alignment.centerLeft,
            child: Padding(
              padding: EdgeInsets.only(left: 11),
              child: SizedBox(width: 2, height: 18, child: ColoredBox(color: TastyColors.brandInk)),
            ),
          ),
          _Stop(
            icon: Icons.person_pin_circle,
            caption: l.deliverTo,
            title: offer.dropoffArea,
            lines: [
              if (offer.dropoffGridDistance != null)
                '${l.distanceFromRestaurant}: ${l.zones(offer.dropoffGridDistance!)}',
              if (offer.dropoffEtaAt != null) '${l.estimatedArrival}: ${_time(offer.dropoffEtaAt!)}',
            ],
          ),
        ],
      ),
    );
  }

  static String _time(DateTime value) {
    final local = value.toLocal();
    return '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }
}

class _Stop extends StatelessWidget {
  const _Stop({required this.icon, required this.caption, required this.title, required this.lines});

  final IconData icon;
  final String caption;
  final String title;
  final List<String> lines;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      container: true,
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 24, color: TastyColors.brandInk),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  caption,
                  style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: TastyColors.onSurfaceVariant),
                ),
                Text(title, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800, height: 1.3)),
                for (final line in lines)
                  Padding(
                    padding: const EdgeInsets.only(top: 2),
                    child: Text(line, style: const TextStyle(fontSize: 14, height: 1.35)),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// The card comes up from the bottom when the offer arrives.
class _SlideUp extends StatelessWidget {
  const _SlideUp({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    if (MediaQuery.disableAnimationsOf(context)) return child;

    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 1, end: 0),
      duration: const Duration(milliseconds: 260),
      curve: Curves.easeOutCubic,
      builder: (context, value, child) => FractionalTranslation(translation: Offset(0, value), child: child),
      child: child,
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
