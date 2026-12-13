import 'dart:math' as math;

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
import '../../services/analytics.dart';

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
    Analytics.instance.trackOnce(AnalyticsEvent.offerShown, offer.id, {'offer_id': offer.id, 'grouped': offer.isGrouped});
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
                      crossAxisAlignment: CrossAxisAlignment.center,
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Semantics(
                                header: true,
                                child: Row(
                                  children: [
                                    Container(
                                      width: 28,
                                      height: 28,
                                      decoration: const BoxDecoration(
                                        color: TastyColors.brandOrange,
                                        shape: BoxShape.circle,
                                      ),
                                      child: const Icon(Icons.bolt, size: 18, color: TastyColors.brandInk),
                                    ),
                                    const SizedBox(width: 8),
                                    Flexible(
                                      child: Text(
                                        l.newOrder,
                                        style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                              const SizedBox(height: 6),
                              Text(
                                formatMoney(offer.payoutCentimes, offer.payoutCurrency),
                                key: const Key('offer-payout'),
                                style: const TextStyle(fontSize: 38, fontWeight: FontWeight.w900, height: 1.05),
                              ),
                              Text(
                                l.youEarn,
                                style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: TastyColors.onSurfaceVariant),
                              ),
                              // Fee + tip before accepting (staging report D5).
                              if (offer.tipCentimes > 0)
                                Text(
                                  l.offerPayWithTip(
                                    formatMoney(offer.tipCentimes, offer.tipCurrency),
                                    offer.tipCurrency == offer.payoutCurrency
                                        ? formatMoney(offer.payoutCentimes + offer.tipCentimes, offer.payoutCurrency)
                                        : '${formatMoney(offer.payoutCentimes, offer.payoutCurrency)} + ${formatMoney(offer.tipCentimes, offer.tipCurrency)}',
                                  ),
                                  key: const Key('offer-tip'),
                                  style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: DriverColors.online),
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
                    const SizedBox(height: 16),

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

                    if (offer.itemCount != null || offer.orderReference != null) ...[
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          if (offer.itemCount != null)
                            DriverChip(
                              key: const Key('offer-items'),
                              label: '${l.items}: ${offer.itemCount}',
                              background: TastyColors.surfaceContainerLow,
                              foreground: TastyColors.brandInk,
                              icon: Icons.shopping_bag_outlined,
                            ),
                          if (offer.orderReference != null)
                            DriverChip(
                              label: offer.orderReference!,
                              background: TastyColors.surfaceContainerLow,
                              foreground: TastyColors.brandInk,
                              icon: Icons.tag,
                            ),
                        ],
                      ),
                    ],
                    const SizedBox(height: 12),
                    SimulatedEstimateNote(detail: l.offerEstimateNote),
                  ],
                  // Pinned, so accepting never requires scrolling - at any
                  // text scale, on any phone.
                  action: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      // A swipe, as in the leading rider apps: an offer
                      // accepted by a bump in a pocket is a delivery the
                      // driver never meant to take. Disabled while a request
                      // is in flight, which is what stops a second swipe
                      // becoming two requests; the idempotency key covers the
                      // retry that still gets through. A screen reader user
                      // accepts with a double tap.
                      SwipeToConfirm(
                        key: const Key('offer-accept'),
                        label: l.acceptOrder,
                        brand: true,
                        icon: Icons.check,
                        busy: session.isBusy,
                        onConfirmed: session.isBusy ? null : () => session.acceptOffer(offer),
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

/// Restaurant, then customer: the trip at a glance, as a two-stop timeline
/// with the distance and the time for each.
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
    final separator = decimalSeparatorFor(context);
    final toRestaurant = here == null || restaurant == null ? null : straightLineMetres(here, restaurant);
    final dropGrid = offer.dropoffGridDistance;

    return Container(
      key: const Key('offer-route'),
      padding: const EdgeInsets.fromLTRB(14, 16, 16, 16),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine, width: 1.5),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _Stop(
            marker: const _StopMarker(filled: true),
            caption: l.pickUp,
            title: '${pickup.restaurant} — ${pickup.branch}',
            subtitle: pickup.address.isEmpty ? null : pickup.address,
            facts: [
              if (toRestaurant != null)
                (
                  Icons.near_me_outlined,
                  l.offerPickupEta(
                    formatDistance(toRestaurant, decimalSeparator: separator),
                    pickupMinutesFor(toRestaurant),
                  ),
                ),
              // The real state of the food (staging report D4), not the
              // branch's usual preparation time.
              if (pickup.foodReady)
                (Icons.check_circle_outline, l.foodIsReady)
              else if (pickup.preparationMinutes != null)
                (Icons.restaurant_outlined, '${l.kitchenNeedsAbout} ${l.minutes(pickup.preparationMinutes!)}'),
            ],
            line: true,
          ),
          _Stop(
            marker: const _StopMarker(filled: false),
            caption: l.deliverTo,
            title: offer.dropoffArea,
            facts: [
              if (dropGrid != null)
                (
                  Icons.straighten,
                  l.offerDropDistance(formatDistance(gridStepsToMetres(dropGrid), decimalSeparator: separator)),
                ),
              if (offer.dropoffEtaAt != null) (Icons.schedule, l.offerArriveBy(_time(offer.dropoffEtaAt!))),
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

/// Minutes to ride to the restaurant, roughly: the straight line a third
/// longer for the streets, at 18 km/h, a city pace on a motorbike in traffic.
/// Said as "about" on screen.
int pickupMinutesFor(double straightMetres) {
  const metresPerMinute = 18000 / 60;
  return math.max(1, (straightMetres * 1.35 / metresPerMinute).ceil());
}

/// Dispatch measures the drop in map cells (H3, resolution 8 in
/// config/dispatch.php), about 800 m from one cell's centre to the next.
/// Shown as "about" a distance, which a driver can picture; "3 zones" meant
/// nothing to them.
double gridStepsToMetres(int steps) => steps <= 0 ? 400 : steps * 800.0;

/// The dot for a stop: filled orange for the restaurant, an orange ring for
/// the customer.
class _StopMarker extends StatelessWidget {
  const _StopMarker({required this.filled});

  final bool filled;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 18,
      height: 18,
      decoration: BoxDecoration(
        color: filled ? TastyColors.brandOrange : TastyColors.surfaceContainerLowest,
        shape: BoxShape.circle,
        border: Border.all(color: filled ? TastyColors.brandOrangeDeep : TastyColors.brandInk, width: 3),
      ),
    );
  }
}

class _Stop extends StatelessWidget {
  const _Stop({
    required this.marker,
    required this.caption,
    required this.title,
    required this.facts,
    this.subtitle,
    this.line = false,
  });

  final Widget marker;
  final String caption;
  final String title;
  final String? subtitle;
  final List<(IconData, String)> facts;

  /// The line down to the next stop.
  final bool line;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      container: true,
      child: IntrinsicHeight(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SizedBox(
              width: 24,
              child: Column(
                children: [
                  const SizedBox(height: 2),
                  marker,
                  if (line)
                    const Expanded(
                      child: Padding(
                        padding: EdgeInsets.symmetric(vertical: 4),
                        child: SizedBox(width: 2, child: ColoredBox(color: TastyColors.brandMuteSoft)),
                      ),
                    ),
                ],
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Padding(
                padding: EdgeInsets.only(bottom: line ? 16 : 0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      caption,
                      style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: TastyColors.onSurfaceVariant),
                    ),
                    Text(title, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w900, height: 1.3)),
                    if (subtitle != null)
                      Padding(
                        padding: const EdgeInsets.only(top: 2),
                        child: Text(subtitle!, style: const TextStyle(fontSize: 14, height: 1.35)),
                      ),
                    for (final (icon, text) in facts)
                      Padding(
                        padding: const EdgeInsets.only(top: 6),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Icon(icon, size: 17, color: TastyColors.brandOrangeDeep),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(text, style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600, height: 1.3)),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ],
        ),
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
