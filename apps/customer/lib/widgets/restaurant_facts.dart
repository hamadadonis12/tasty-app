import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../domain/models/browse_models.dart';
import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../state/app_state.dart';

/// "Free delivery", "Delivery 2 000 FC", or null when the server did not
/// say what delivery to the chosen point costs (customer app "Browse &
/// menu", plan F3). The busy-time fee is not in it; checkout adds that on a
/// line of its own.
String? deliveryFeeLabel(Restaurant restaurant) {
  if (restaurant.freeDelivery) return tr('Free delivery');
  final fee = restaurant.deliveryFeeCentimes;
  if (fee == null) return null;
  if (fee == 0) return tr('Free delivery');
  return tr('Delivery {amount}', {'amount': formatMoney(fee, restaurant.currency)});
}

/// "15% off", "5 000 FC off" (customer app "Deals").
String offerLabel(StorefrontOffer offer) => offer.isPercent
    ? tr('{percent}% off', {'percent': offer.percentText})
    : tr('{amount} off', {'amount': formatMoney(offer.amountMinor, offer.currency)});

/// A restaurant's own offer as a short badge (close-out): "20% off",
/// "5 000 FC off", "Free delivery", "Buy 2, get 1 free". The server's
/// headline for a kind this version does not know.
String dealLabel(RestaurantDeal deal) => switch (deal.kind) {
      'percent' => tr('{percent}% off', {'percent': deal.percentText}),
      'fixed' => tr('{amount} off', {'amount': formatMoney(deal.amountMinor, deal.currency)}),
      'free_delivery' => tr('Free delivery'),
      'buy_x_get_y' when deal.buyQuantity != null && deal.getQuantity != null =>
        tr('Buy {buy}, get {get} free', {'buy': deal.buyQuantity, 'get': deal.getQuantity}),
      _ => deal.headline,
    };

/// The conditions of an offer, in plain words, one per line: the minimum,
/// the ceiling, first order only, the end date.
List<String> offerConditions(StorefrontOffer offer) => [
      if (offer.minSubtotalMinor > 0)
        tr('On orders of {amount} or more', {'amount': formatMoney(offer.minSubtotalMinor, offer.currency)}),
      if (offer.maxDiscountMinor != null)
        tr('Up to {amount} off', {'amount': formatMoney(offer.maxDiscountMinor!, offer.currency)}),
      if (offer.firstOrderOnly) tr('Your first order only'),
      if (offer.endsAt != null)
        tr('Until {date}', {'date': _shortDate(offer.endsAt!)}),
      tr('One use per customer. Type the code at checkout.'),
    ];

String _shortDate(DateTime d) =>
    '${d.day.toString().padLeft(2, '0')}/${d.month.toString().padLeft(2, '0')}/${d.year}';

/// What a restaurant row says before the customer taps (plan F2, F3):
/// rating with how many rated, the time, and the delivery fee. Each part
/// only when the server gave it; the parts wrap to a second line rather
/// than being cut at a large text size.
class RestaurantFactsLine extends StatelessWidget {
  const RestaurantFactsLine({super.key, required this.restaurant, this.dense = false});

  final Restaurant restaurant;

  /// Smaller icons, for the narrow cards of a rail.
  final bool dense;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final style = text.labelMedium;
    final iconSize = dense ? 14.0 : 15.0;
    final fee = deliveryFeeLabel(restaurant);

    Widget fact(IconData icon, String label, {Color? color, Key? key}) => Row(
          key: key,
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(icon, size: iconSize, color: color ?? scheme.onSurfaceVariant),
            const SizedBox(width: 3),
            Flexible(
              child: Text(
                label,
                style: style?.copyWith(color: color),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ],
        );

    return Wrap(
      spacing: 10,
      runSpacing: 2,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        if (restaurant.hasRating)
          Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.star_rounded, size: iconSize, color: scheme.primary),
              const SizedBox(width: 2),
              Text(restaurant.rating.toStringAsFixed(1), style: style?.copyWith(fontWeight: FontWeight.w700)),
              if (restaurant.reviewCount > 0)
                Text(' (${restaurant.reviewCount})', style: style?.copyWith(color: scheme.onSurfaceVariant)),
            ],
          ),
        fact(Icons.schedule, restaurant.etaRange),
        if (fee != null)
          fact(
            Icons.pedal_bike,
            fee,
            key: Key('row-fee-${restaurant.id}'),
            color: restaurant.freeDelivery || restaurant.deliveryFeeCentimes == 0 ? TastyColors.success : null,
          ),
      ],
    );
  }
}

/// The best deal on a restaurant, as a small label: its first advertised
/// code ("15% off"), or else its first offer of its own ("20% off", "Free
/// delivery"). Nothing when there is none.
class RestaurantDealTag extends StatelessWidget {
  const RestaurantDealTag({super.key, required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final offer = restaurant.offers.isEmpty ? null : restaurant.offers.first;
    final deal = restaurant.deals.isEmpty ? null : restaurant.deals.first;
    final label = offer != null
        ? offerLabel(offer)
        : deal != null
            ? dealLabel(deal)
            : null;
    if (label == null) return const SizedBox.shrink();
    return DealPill(key: Key('row-deal-${restaurant.id}'), label: label);
  }
}

/// A short orange-on-cream label: "15% off".
class DealPill extends StatelessWidget {
  const DealPill({super.key, required this.label, this.icon = Icons.local_offer_outlined});

  final String label;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: TastyRadii.fullRadius,
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 13, color: scheme.onPrimaryContainer),
          const SizedBox(width: 4),
          Flexible(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: text.labelSmall?.copyWith(
                color: scheme.onPrimaryContainer,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
