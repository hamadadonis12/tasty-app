import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../domain/models/browse_models.dart';
import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../state/app_state.dart';

/// "15% off", "5 000 FC off" (customer app "Deals", plan F4): the server's
/// own wording when it sent one, worked out here otherwise.
String offerLabel(StorefrontOffer offer) =>
    offer.label ??
    (offer.isPercent
        ? tr('{percent}% off', {'percent': offer.percentText})
        : tr('{amount} off', {'amount': formatMoney(offer.amountMinor, offer.currency)}));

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
/// the ceiling, first order only, the end date. The server's own sentences
/// when it sent them (plan F4: they also name the code to type).
List<String> offerConditions(StorefrontOffer offer) => offer.conditions.isNotEmpty
    ? offer.conditions
    : [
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
