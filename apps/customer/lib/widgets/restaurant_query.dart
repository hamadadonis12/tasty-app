import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../models/restaurant.dart';
import 'filter_chips.dart';

/// How the restaurant list is ordered (Home 2027, filter sheet).
enum RestaurantSort { recommended, fastest, topRated, lowestFee }

extension RestaurantSortWords on RestaurantSort {
  String get label => switch (this) {
        RestaurantSort.recommended => tr('Recommended'),
        RestaurantSort.fastest => tr('Fastest delivery'),
        RestaurantSort.topRated => tr('Rating (high to low)'),
        RestaurantSort.lowestFee => tr('Lowest delivery fee'),
      };
}

/// Everything the customer chose to narrow the restaurant list: the sort,
/// "show only" switches, price levels and cuisines. One value, shared by the
/// sticky bar on Home and its two sheets.
@immutable
class RestaurantQuery {
  const RestaurantQuery({
    this.sort = RestaurantSort.recommended,
    this.only = const {},
    this.prices = const {},
    this.cuisines = const {},
  });

  final RestaurantSort sort;

  /// Open now, free delivery, top rated. "Offers" is a separate switch on
  /// the bar, passed to [apply].
  final Set<RestaurantFilter> only;
  final Set<String> prices;
  final Set<String> cuisines;

  static const empty = RestaurantQuery();

  RestaurantQuery copyWith({
    RestaurantSort? sort,
    Set<RestaurantFilter>? only,
    Set<String>? prices,
    Set<String>? cuisines,
  }) =>
      RestaurantQuery(
        sort: sort ?? this.sort,
        only: only ?? this.only,
        prices: prices ?? this.prices,
        cuisines: cuisines ?? this.cuisines,
      );

  /// How many choices are on, for the badge on the Filters button.
  int get filterCount => (sort == RestaurantSort.recommended ? 0 : 1) + only.length + prices.length;

  bool get isEmpty => filterCount == 0 && cuisines.isEmpty;

  /// The cuisines a restaurant lists, as words ("Burgers, Chicken").
  static List<String> cuisinesOf(Restaurant r) =>
      r.cuisine.split(RegExp(r'[,·/]')).map((c) => c.trim()).where((c) => c.isNotEmpty).toList();

  /// Every cuisine offered in [list], most restaurants first.
  static List<String> cuisinesIn(List<Restaurant> list) {
    final count = <String, int>{};
    for (final r in list) {
      for (final c in cuisinesOf(r)) {
        count[c] = (count[c] ?? 0) + 1;
      }
    }
    final names = count.keys.toList()
      ..sort((a, b) {
        final byCount = count[b]!.compareTo(count[a]!);
        return byCount != 0 ? byCount : a.compareTo(b);
      });
    return names;
  }

  /// The price levels used in [list] ("$", "$$", "$$$").
  static List<String> pricesIn(List<Restaurant> list) {
    final levels = list.map((r) => r.priceLevel.trim()).where((p) => p.isNotEmpty).toSet().toList()
      ..sort((a, b) => a.length.compareTo(b.length));
    return levels;
  }

  List<Restaurant> apply(List<Restaurant> list, {bool offers = false}) {
    final kept = RestaurantFilters.apply(list, only.where((f) => f != RestaurantFilter.fastest).toSet()).where((r) {
      if (offers && !r.hasDeal) return false;
      if (prices.isNotEmpty && !prices.contains(r.priceLevel.trim())) return false;
      if (cuisines.isNotEmpty && !cuisinesOf(r).any(cuisines.contains)) return false;
      return true;
    }).toList();

    // A stable sort: equal restaurants keep the server's order.
    final position = {for (var i = 0; i < kept.length; i++) kept[i]: i};
    int tie(Restaurant a, Restaurant b) => position[a]!.compareTo(position[b]!);
    int eta(Restaurant r) => r.etaMinutes > 0 ? r.etaMinutes : 1 << 30;
    int fee(Restaurant r) => r.freeDelivery ? 0 : (r.deliveryFeeCentimes ?? 1 << 30);
    switch (sort) {
      case RestaurantSort.recommended:
        break;
      case RestaurantSort.fastest:
        kept.sort((a, b) {
          final c = eta(a).compareTo(eta(b));
          return c != 0 ? c : tie(a, b);
        });
      case RestaurantSort.topRated:
        kept.sort((a, b) {
          final c = b.rating.compareTo(a.rating);
          return c != 0 ? c : tie(a, b);
        });
      case RestaurantSort.lowestFee:
        kept.sort((a, b) {
          final c = fee(a).compareTo(fee(b));
          return c != 0 ? c : tie(a, b);
        });
    }
    return kept;
  }
}

/// The bar above the restaurant list that stays at the top while the list
/// Height of the pinned filter bar, taller when the type is large so the
/// chips are not clipped (Home at 320 px and 200%).
double restaurantFilterBarHeight(BuildContext context) =>
    56 + (MediaQuery.textScalerOf(context).scale(13) / 13 - 1).clamp(0.0, 1.0) * 24;

/// scrolls: Filters (sheet), Cuisines (sheet), then quick switches.
class RestaurantFilterBar extends StatelessWidget {
  const RestaurantFilterBar({
    super.key,
    required this.restaurants,
    required this.query,
    required this.offers,
    required this.onChanged,
  });

  final List<Restaurant> restaurants;
  final RestaurantQuery query;
  final bool offers;
  final void Function(RestaurantQuery query, bool offers) onChanged;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final count = query.filterCount;
    // Only switches that can match something here: no "Top rated" before
    // any restaurant has a rating (plan F5).
    final offered = RestaurantFilters.offered(restaurants);
    final quick = <(RestaurantFilter, String)>[
      (RestaurantFilter.topRated, tr('Top rated')),
      (RestaurantFilter.freeDelivery, tr('Free delivery')),
      (RestaurantFilter.openNow, tr('Open now')),
    ].where((q) => offered.contains(q.$1)).toList();

    Widget chip({
      required Key key,
      required String label,
      required bool on,
      required VoidCallback onTap,
      IconData? icon,
      bool dropdown = false,
      int badge = 0,
    }) =>
        Padding(
          padding: const EdgeInsets.only(right: 8),
          child: Material(
            color: on ? scheme.onSurface : scheme.surfaceContainerLowest,
            shape: StadiumBorder(side: BorderSide(color: on ? scheme.onSurface : scheme.outlineVariant)),
            child: InkWell(
              key: key,
              customBorder: const StadiumBorder(),
              onTap: () {
                HapticFeedback.selectionClick();
                onTap();
              },
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (icon != null) ...[
                      Icon(icon, size: 16, color: on ? scheme.surface : scheme.onSurface),
                      const SizedBox(width: 6),
                    ],
                    Text(
                      label,
                      style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: on ? scheme.surface : scheme.onSurface),
                    ),
                    if (badge > 0) ...[
                      const SizedBox(width: 6),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
                        decoration: BoxDecoration(color: scheme.primary, borderRadius: BorderRadius.circular(10)),
                        child: Text('$badge', style: TextStyle(fontSize: 11, fontWeight: FontWeight.w700, color: scheme.onPrimary)),
                      ),
                    ],
                    if (dropdown) ...[
                      const SizedBox(width: 2),
                      Icon(Icons.keyboard_arrow_down_rounded, size: 18, color: on ? scheme.surface : scheme.onSurface),
                    ],
                  ],
                ),
              ),
            ),
          ),
        );

    return Container(
      color: scheme.surface,
      height: restaurantFilterBarHeight(context),
      child: ListView(
        key: const Key('home-filter-bar'),
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage, vertical: 8),
        children: [
          chip(
            key: const Key('home-filter-sheet'),
            label: tr('Filters'),
            icon: Icons.tune_rounded,
            on: count > 0,
            badge: count,
            dropdown: true,
            onTap: () async {
              final next = await showRestaurantFilterSheet(context, restaurants: restaurants, query: query);
              if (next != null) onChanged(next, offers);
            },
          ),
          chip(
            key: const Key('home-cuisine-sheet'),
            label: query.cuisines.isEmpty ? tr('Cuisines') : tr('Cuisines ({count})', {'count': query.cuisines.length}),
            icon: Icons.restaurant_menu_rounded,
            on: query.cuisines.isNotEmpty,
            dropdown: true,
            onTap: () async {
              final next = await showCuisineSheet(context, restaurants: restaurants, selected: query.cuisines);
              if (next != null) onChanged(query.copyWith(cuisines: next), offers);
            },
          ),
          chip(
            key: const Key('home-filter-offers'),
            label: tr('Offers'),
            icon: Icons.local_offer_outlined,
            on: offers,
            onTap: () => onChanged(query, !offers),
          ),
          for (final (filter, label) in quick)
            chip(
              key: Key('home-filter-${filter.name}'),
              label: label,
              on: query.only.contains(filter),
              onTap: () {
                final next = {...query.only};
                next.contains(filter) ? next.remove(filter) : next.add(filter);
                onChanged(query.copyWith(only: next), offers);
              },
            ),
        ],
      ),
    );
  }
}

/// Keeps [RestaurantFilterBar] pinned under the top while the list scrolls.
class RestaurantFilterBarDelegate extends SliverPersistentHeaderDelegate {
  RestaurantFilterBarDelegate(this.child, {required this.extent});

  final Widget child;
  final double extent;

  @override
  double get minExtent => extent;

  @override
  double get maxExtent => extent;

  @override
  Widget build(BuildContext context, double shrinkOffset, bool overlapsContent) => Material(
        elevation: overlapsContent || shrinkOffset > 0 ? 1 : 0,
        color: Theme.of(context).colorScheme.surface,
        child: child,
      );

  @override
  bool shouldRebuild(RestaurantFilterBarDelegate oldDelegate) =>
      oldDelegate.child != child || oldDelegate.extent != extent;
}

Future<T?> _sheet<T>(BuildContext context, Widget child) => showModalBottomSheet<T>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      backgroundColor: Theme.of(context).colorScheme.surface,
      shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(28))),
      builder: (_) => child,
    );

/// Sort, "show only" and price, then Clear all / Apply (Home 2027).
Future<RestaurantQuery?> showRestaurantFilterSheet(
  BuildContext context, {
  required List<Restaurant> restaurants,
  required RestaurantQuery query,
}) =>
    _sheet<RestaurantQuery>(context, _FilterSheet(restaurants: restaurants, initial: query));

class _FilterSheet extends StatefulWidget {
  const _FilterSheet({required this.restaurants, required this.initial});

  final List<Restaurant> restaurants;
  final RestaurantQuery initial;

  @override
  State<_FilterSheet> createState() => _FilterSheetState();
}

class _FilterSheetState extends State<_FilterSheet> {
  late RestaurantQuery _q = widget.initial;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final prices = RestaurantQuery.pricesIn(widget.restaurants);
    final offered = RestaurantFilters.offered(widget.restaurants).where((f) => f != RestaurantFilter.fastest);
    final matching = _q.apply(widget.restaurants).length;

    return Padding(
      padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, 16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(tr('Filters'), key: const Key('filter-sheet-title'), style: text.titleLarge, textAlign: TextAlign.center),
          const SizedBox(height: 12),
          Flexible(
            child: ListView(
              shrinkWrap: true,
              children: [
                Text(tr('Sort by'), style: text.titleSmall),
                for (final sort in RestaurantSort.values)
                  ListTile(
                    key: Key('filter-sort-${sort.name}'),
                    contentPadding: EdgeInsets.zero,
                    dense: true,
                    selected: _q.sort == sort,
                    leading: Icon(
                      _q.sort == sort ? Icons.radio_button_checked : Icons.radio_button_unchecked,
                      color: _q.sort == sort ? scheme.primary : scheme.onSurfaceVariant,
                    ),
                    title: Text(sort.label, style: TextStyle(color: scheme.onSurface)),
                    onTap: () => setState(() => _q = _q.copyWith(sort: sort)),
                  ),
                const SizedBox(height: 8),
                Text(tr('Show only'), style: text.titleSmall),
                for (final f in offered)
                  CheckboxListTile(
                    key: Key('filter-only-${f.name}'),
                    contentPadding: EdgeInsets.zero,
                    dense: true,
                    controlAffinity: ListTileControlAffinity.leading,
                    value: _q.only.contains(f),
                    title: Text(f.label),
                    onChanged: (v) => setState(() {
                      final next = {..._q.only};
                      v == true ? next.add(f) : next.remove(f);
                      _q = _q.copyWith(only: next);
                    }),
                  ),
                if (prices.length > 1) ...[
                  const SizedBox(height: 8),
                  Text(tr('Price range'), style: text.titleSmall),
                  const SizedBox(height: 8),
                  Row(
                    children: [
                      for (final p in prices)
                        Expanded(
                          child: Padding(
                            padding: const EdgeInsets.only(right: 8),
                            child: OutlinedButton(
                              key: Key('filter-price-$p'),
                              onPressed: () => setState(() {
                                final next = {..._q.prices};
                                next.contains(p) ? next.remove(p) : next.add(p);
                                _q = _q.copyWith(prices: next);
                              }),
                              style: OutlinedButton.styleFrom(
                                minimumSize: const Size(0, 44),
                                backgroundColor: _q.prices.contains(p) ? scheme.onSurface : null,
                                foregroundColor: _q.prices.contains(p) ? scheme.surface : scheme.onSurface,
                              ),
                              child: Text(p),
                            ),
                          ),
                        ),
                    ],
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 12),
          Row(
            children: [
              Expanded(
                child: OutlinedButton(
                  key: const Key('filter-sheet-clear'),
                  onPressed: () => setState(() => _q = RestaurantQuery(cuisines: _q.cuisines)),
                  style: OutlinedButton.styleFrom(minimumSize: const Size(0, 52)),
                  child: Text(tr('Clear all')),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                flex: 2,
                child: FilledButton(
                  key: const Key('filter-sheet-apply'),
                  onPressed: () => Navigator.of(context).pop(_q),
                  style: FilledButton.styleFrom(minimumSize: const Size(0, 52)),
                  child: Text(matching == 1 ? tr('Show 1 restaurant') : tr('Show {count} restaurants', {'count': matching})),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// A grid of the cuisines on offer here, choose any, then Apply.
Future<Set<String>?> showCuisineSheet(
  BuildContext context, {
  required List<Restaurant> restaurants,
  required Set<String> selected,
}) =>
    _sheet<Set<String>>(context, _CuisineSheet(restaurants: restaurants, initial: selected));

class _CuisineSheet extends StatefulWidget {
  const _CuisineSheet({required this.restaurants, required this.initial});

  final List<Restaurant> restaurants;
  final Set<String> initial;

  @override
  State<_CuisineSheet> createState() => _CuisineSheetState();
}

class _CuisineSheetState extends State<_CuisineSheet> {
  late Set<String> _chosen = {...widget.initial};

  static IconData _icon(String cuisine) {
    final c = cuisine.toLowerCase();
    if (c.contains('burger')) return Icons.lunch_dining_rounded;
    if (c.contains('pizza')) return Icons.local_pizza_rounded;
    if (c.contains('chicken') || c.contains('wing') || c.contains('grill')) return Icons.kebab_dining_rounded;
    if (c.contains('dessert') || c.contains('crêpe') || c.contains('crepe') || c.contains('waffle')) return Icons.icecream_rounded;
    if (c.contains('coffee') || c.contains('café') || c.contains('cafe')) return Icons.local_cafe_rounded;
    if (c.contains('salad') || c.contains('healthy')) return Icons.eco_rounded;
    if (c.contains('drink') || c.contains('juice')) return Icons.local_drink_rounded;
    if (c.contains('fish') || c.contains('sea')) return Icons.set_meal_rounded;
    return Icons.restaurant_rounded;
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final cuisines = RestaurantQuery.cuisinesIn(widget.restaurants);

    Widget tile(String? cuisine) {
      final on = cuisine == null ? _chosen.isEmpty : _chosen.contains(cuisine);
      return InkWell(
        key: Key('cuisine-${cuisine ?? 'all'}'),
        borderRadius: BorderRadius.circular(16),
        onTap: () => setState(() {
          if (cuisine == null) {
            _chosen = {};
          } else if (!_chosen.remove(cuisine)) {
            _chosen.add(cuisine);
          }
        }),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 60,
              height: 60,
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: on ? scheme.primary : scheme.surfaceContainer,
              ),
              child: Icon(cuisine == null ? Icons.apps_rounded : _icon(cuisine), color: on ? scheme.onPrimary : scheme.onSurface),
            ),
            const SizedBox(height: 6),
            Text(
              cuisine ?? tr('All'),
              maxLines: 2,
              textAlign: TextAlign.center,
              overflow: TextOverflow.ellipsis,
              style: text.labelMedium?.copyWith(fontWeight: on ? FontWeight.w700 : FontWeight.w500),
            ),
          ],
        ),
      );
    }

    return Padding(
      padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, 16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(tr('Cuisines'), key: const Key('cuisine-sheet-title'), style: text.titleLarge, textAlign: TextAlign.center),
          const SizedBox(height: 16),
          Flexible(
            child: GridView.count(
              shrinkWrap: true,
              crossAxisCount: 4,
              mainAxisSpacing: 14,
              crossAxisSpacing: 8,
              childAspectRatio: 0.72,
              children: [tile(null), for (final c in cuisines) tile(c)],
            ),
          ),
          const SizedBox(height: 12),
          FilledButton(
            key: const Key('cuisine-sheet-apply'),
            onPressed: () => Navigator.of(context).pop(_chosen),
            style: FilledButton.styleFrom(minimumSize: const Size(0, 52)),
            child: Text(tr('Apply')),
          ),
        ],
      ),
    );
  }
}
