import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../features/session/customer_services.dart';
import '../../features/session/customer_session.dart';
import '../../widgets/filter_chips.dart';
import '../../widgets/placeholder_list.dart';
import '../../widgets/restaurant_row.dart';

import '../../models/restaurant.dart';
import '../../features/catalogue/search_text.dart';
import '../../l10n/tr.dart';

/// Lightweight "all restaurants in category X" screen. Used by the home
/// category circles so a customer who taps "Shawarma" lands on a real list
/// of shawarma spots instead of the coupon wallet.
///
/// [categoryLabel] is the human-friendly title shown in the app bar
/// ("Healthy", "Late Night"). [tags] is the list of cuisine / mood tags
/// any of which is enough to match a restaurant (case-insensitive); none
/// lists every restaurant that delivers to the customer.
///
/// The same rows and filter chips as Home (HungerStation plan F3, F5, F6):
/// open first, the closed ones at the bottom under their own heading, and
/// the list follows the catalogue when it changes.
class CategoryRestaurantsScreen extends StatefulWidget {
  const CategoryRestaurantsScreen({
    super.key,
    required this.categoryLabel,
    required this.tags,
  });

  final String categoryLabel;
  final List<String> tags;

  @override
  State<CategoryRestaurantsScreen> createState() => _CategoryRestaurantsScreenState();
}

class _CategoryRestaurantsScreenState extends State<CategoryRestaurantsScreen> {
  Set<RestaurantFilter> _active = const {};

  List<Restaurant> _matches() {
    final tags = widget.tags;
    // No tags: every restaurant that delivers here, for "See All" (TL-053).
    return CustomerServices.instance.catalogue.restaurants.where((r) {
      if (tags.isEmpty) return true;
      // Codes and names, accents and hyphens forgiven (QA TL-024).
      final hay = '${r.cuisine} ${r.tags.join(' ')} ${r.name}';
      return tags.any((t) => SearchText.matches(hay, t));
    }).toList()..sort((a, b) => b.rating.compareTo(a.rating));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final catalogue = CustomerServices.instance.catalogue;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(widget.categoryLabel),
        centerTitle: true,
      ),
      body: ListenableBuilder(
        listenable: catalogue,
        builder: (context, _) {
          final matches = _matches();
          if (matches.isEmpty && catalogue.status == DiscoveryStatus.loading) {
            return const Padding(
              padding: EdgeInsets.all(TastySpacing.marginPage),
              child: PlaceholderList(),
            );
          }
          if (matches.isEmpty) return _empty(scheme, text);

          final shown = RestaurantFilters.apply(matches, _active);
          final open = shown.where((r) => r.canOrder).toList();
          final closed = shown.where((r) => !r.canOrder).toList();
          Widget row(Restaurant r) => Padding(
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                child: RestaurantRow(restaurant: r),
              );

          return ListView(
            key: const Key('category-list'),
            padding: const EdgeInsets.symmetric(vertical: TastySpacing.marginPage),
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackSm),
                child: Text(
                  tr('{matchesLength} restaurants serve {categoryLabel} near you', {'matchesLength': matches.length, 'categoryLabel': widget.categoryLabel}),
                  style: text.bodyMedium?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
              FilterChips(
                offered: RestaurantFilters.offered(matches),
                active: _active,
                resultCount: shown.length,
                onChanged: (next) => setState(() => _active = next),
              ),
              const SizedBox(height: TastySpacing.stackMd),
              if (shown.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                  child: FilterNoMatch(onClear: () => setState(() => _active = const {})),
                ),
              for (final r in open) ...[row(r), const SizedBox(height: TastySpacing.stackMd)],
              if (closed.isNotEmpty) ...[
                Padding(
                  padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackSm, TastySpacing.marginPage, TastySpacing.stackMd),
                  child: Text(tr('Closed now'), key: const Key('category-closed-header'), style: text.titleMedium),
                ),
                for (final r in closed) ...[row(r), const SizedBox(height: TastySpacing.stackMd)],
              ],
            ],
          );
        },
      ),
    );
  }

  Widget _empty(ColorScheme scheme, TextTheme text) => Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 88,
                height: 88,
                decoration: BoxDecoration(
                  color: scheme.surfaceContainer,
                  shape: BoxShape.circle,
                ),
                child: Icon(
                  Icons.restaurant_outlined,
                  size: 40,
                  color: scheme.onSurfaceVariant,
                ),
              ),
              const SizedBox(height: TastySpacing.stackMd),
              Text(
                tr('No restaurants matched "{categoryLabel}"', {'categoryLabel': widget.categoryLabel}),
                textAlign: TextAlign.center,
                style: text.titleMedium,
              ),
              const SizedBox(height: 6),
              Text(
                tr('Try a different category from the home screen.'),
                textAlign: TextAlign.center,
                style: text.bodySmall?.copyWith(
                  color: scheme.onSurfaceVariant,
                ),
              ),
            ],
          ),
        ),
      );
}
