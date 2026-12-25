import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../models/restaurant.dart';

/// The sort and filter chips above a restaurant list (HungerStation plan
/// F5). Only real ones, worked out from what the restaurant list carries.
enum RestaurantFilter {
  /// Taking orders now (busy counts: it is only slower).
  openNow,

  /// Shortest time first. A sort, not a filter.
  fastest,

  /// Rated 4 or more by at least 10 customers.
  topRated,

  /// No delivery fee to the chosen address.
  freeDelivery,
}

extension RestaurantFilterWords on RestaurantFilter {
  String get label => switch (this) {
        RestaurantFilter.openNow => tr('Open now'),
        RestaurantFilter.fastest => tr('Fastest'),
        RestaurantFilter.topRated => tr('Top rated'),
        RestaurantFilter.freeDelivery => tr('Free delivery'),
      };

  IconData get icon => switch (this) {
        RestaurantFilter.openNow => Icons.schedule,
        RestaurantFilter.fastest => Icons.bolt,
        RestaurantFilter.topRated => Icons.star_rounded,
        RestaurantFilter.freeDelivery => Icons.pedal_bike,
      };
}

/// The rules behind the chips, kept apart from the widgets so a list and a
/// test apply them the same way.
class RestaurantFilters {
  const RestaurantFilters._();

  static bool isTopRated(Restaurant r) => r.rating >= 4 && r.reviewCount >= 10;

  /// [list] with every chip in [active] applied. The order is kept, except
  /// that "Fastest" sorts by the estimate (restaurants without one last).
  static List<Restaurant> apply(List<Restaurant> list, Set<RestaurantFilter> active) {
    final out = list.where((r) {
      if (active.contains(RestaurantFilter.openNow) && !r.canOrder) return false;
      if (active.contains(RestaurantFilter.topRated) && !isTopRated(r)) return false;
      if (active.contains(RestaurantFilter.freeDelivery) && r.deliveryFeeCentimes != 0) return false;
      return true;
    }).toList();
    if (active.contains(RestaurantFilter.fastest)) {
      final position = {for (var i = 0; i < out.length; i++) out[i]: i};
      int eta(Restaurant r) => r.etaMinutes > 0 ? r.etaMinutes : 1 << 30;
      out.sort((a, b) {
        final byEta = eta(a).compareTo(eta(b));
        return byEta != 0 ? byEta : position[a]!.compareTo(position[b]!);
      });
    }
    return out;
  }

  /// The chips worth offering for [list]: "Open now" and "Fastest" always
  /// (plan F5's first three), "Top rated" once anybody has been rated, and
  /// "Free delivery" once the list says what delivery costs. A chip with no
  /// data behind it would only ever empty the list.
  static List<RestaurantFilter> offered(List<Restaurant> list) => [
        RestaurantFilter.openNow,
        RestaurantFilter.fastest,
        if (list.any((r) => r.hasRating)) RestaurantFilter.topRated,
        if (list.any((r) => r.deliveryFeeCentimes != null)) RestaurantFilter.freeDelivery,
      ];
}

/// One row of chips that scrolls sideways, with the number of results
/// beneath. The list updates in place: no new page (plan §3 `FilterChips`).
class FilterChips extends StatelessWidget {
  const FilterChips({
    super.key,
    required this.offered,
    required this.active,
    required this.onChanged,
    required this.resultCount,
    this.padding = const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
  });

  final List<RestaurantFilter> offered;
  final Set<RestaurantFilter> active;
  final ValueChanged<Set<RestaurantFilter>> onChanged;
  final int resultCount;
  final EdgeInsetsGeometry padding;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final scale = MediaQuery.textScalerOf(context).scale(14) / 14;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      mainAxisSize: MainAxisSize.min,
      children: [
        SizedBox(
          height: 48 + (scale - 1).clamp(0.0, 1.5) * 18,
          child: ListView.separated(
            key: const Key('filter-chips'),
            scrollDirection: Axis.horizontal,
            padding: padding,
            itemCount: offered.length,
            separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.stackSm),
            itemBuilder: (context, i) {
              final filter = offered[i];
              final on = active.contains(filter);
              return Center(
                child: FilterChip(
                  key: Key('filter-${filter.name}'),
                  avatar: Icon(filter.icon, size: 18, color: on ? scheme.onPrimary : scheme.primary),
                  showCheckmark: false,
                  label: Text(filter.label),
                  selected: on,
                  // The app's one chip (theme): 13 text, orange when picked.
                  labelStyle: text.labelMedium?.copyWith(
                    color: on ? scheme.onPrimary : scheme.onSurface,
                    fontWeight: on ? FontWeight.w700 : FontWeight.w500,
                  ),
                  onSelected: (value) {
                    HapticFeedback.selectionClick();
                    final next = {...active};
                    value ? next.add(filter) : next.remove(filter);
                    onChanged(next);
                  },
                ),
              );
            },
          ),
        ),
        if (active.isNotEmpty)
          Padding(
            padding: padding.add(const EdgeInsets.only(top: 4)),
            child: Semantics(
              liveRegion: true,
              child: Text(
                resultCount == 1 ? tr('1 restaurant') : tr('{count} restaurants', {'count': resultCount}),
                key: const Key('filter-count'),
                style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ),
          ),
      ],
    );
  }
}

/// Nothing matches the chips: say so, with a way back (plan F5).
class FilterNoMatch extends StatelessWidget {
  const FilterNoMatch({super.key, required this.onClear});

  final VoidCallback onClear;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      key: const Key('filter-no-match'),
      width: double.infinity,
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        children: [
          Icon(Icons.filter_alt_off_outlined, size: 32, color: scheme.onSurface),
          const SizedBox(height: TastySpacing.stackSm),
          Text(tr('No restaurant matches.'), style: text.titleMedium, textAlign: TextAlign.center),
          const SizedBox(height: TastySpacing.stackMd),
          OutlinedButton(
            key: const Key('filter-clear'),
            onPressed: () {
              HapticFeedback.selectionClick();
              onClear();
            },
            style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)),
            child: Text(tr('Clear filters')),
          ),
        ],
      ),
    );
  }
}
