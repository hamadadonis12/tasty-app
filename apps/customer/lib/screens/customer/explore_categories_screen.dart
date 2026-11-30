import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../widgets/browse_layout_toggle.dart';
import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import 'restaurant_detail_screen.dart';
import 'smart_search_screen.dart';
import '../../l10n/tr.dart';

/// `explore_categories` from the Stitch reference.
///
/// Grid of cuisine categories: each tile is a glassy card with a hero
/// image, name, and a "trending" or "near you" sub-line.
class ExploreCategoriesScreen extends StatelessWidget {
  const ExploreCategoriesScreen({super.key});

  // Each tile carries the tag it filters the restaurant catalog with so a
  // category tap routes the customer to a restaurant that actually serves
  // that cuisine (issue #4 fix). The fallback restaurant is used only when
  // the catalog has no match for the tag.
  static const _items = <_CategoryItem>[
    _CategoryItem(
      'Burgers',
      'assets/restaurants/cheese-burger.jpg',
      tag: 'burger',
      trending: true,
    ),
    _CategoryItem(
      'Shawarma',
      'assets/restaurants/plateau-mix-shawarma.jpg',
      tag: 'shawarma',
    ),
    _CategoryItem(
      'Congolese',
      'assets/restaurants/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
      tag: 'congolese',
      trending: true,
    ),
    _CategoryItem(
      'Pizza',
      'assets/restaurants/crispy-chicken-burger.jpg',
      tag: 'pizza',
    ),
    _CategoryItem(
      'Healthy',
      'assets/restaurants/buffalo-chicken-salad.jpg',
      tag: 'healthy',
    ),
    _CategoryItem(
      'Desserts',
      'assets/restaurants/tacos-glaces.jpg',
      tag: 'dessert',
    ),
    _CategoryItem(
      'Cafés',
      'assets/restaurants/pain-au-chocolat.jpg',
      tag: 'cafe',
    ),
    _CategoryItem(
      'Late Night',
      'assets/restaurants/crepe-au-chocolat.jpg',
      tag: 'comfort',
      trending: true,
    ),
  ];

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        title: Text(tr('Explore')),
        leading: const BackButton(),
        actions: [
          IconButton(
            onPressed: () {
              HapticFeedback.lightImpact();
              Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const SmartSearchScreen()),
              );
            },
            icon: const Icon(Icons.search),
          ),
          const SizedBox(width: 4),
        ],
      ),
      body: CustomScrollView(
        slivers: [
          SliverPadding(
            padding: const EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.stackSm,
              TastySpacing.marginPage,
              TastySpacing.stackMd,
            ),
            sliver: SliverToBoxAdapter(
              // The blurb and the view switch share a line, wrapping rather
              // than colliding once the type is large.
              child: Wrap(
                alignment: WrapAlignment.spaceBetween,
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: TastySpacing.stackSm,
                runSpacing: TastySpacing.stackSm,
                children: [
                  Text(
                    tr('Browse 41 cuisines from Kinshasa & Brazzaville'),
                    style: text.bodyMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                  const BrowseLayoutToggle(),
                ],
              ),
            ),
          ),
          // The same preference the restaurant listing follows: two tiles a
          // row when browsing by picture, one compact row each when the
          // customer would rather scan names.
          ListenableBuilder(
            listenable: AppState.instance,
            builder: (context, _) {
              final asCards =
                  AppState.instance.restaurantLayout ==
                  RestaurantListLayout.card;
              return SliverPadding(
                padding: const EdgeInsets.symmetric(
                  horizontal: TastySpacing.marginPage,
                ),
                sliver: asCards
                    ? SliverGrid(
                        gridDelegate:
                            const SliverGridDelegateWithFixedCrossAxisCount(
                              crossAxisCount: 2,
                              mainAxisSpacing: TastySpacing.gutterCard,
                              crossAxisSpacing: TastySpacing.gutterCard,
                              childAspectRatio: 0.95,
                            ),
                        delegate: SliverChildBuilderDelegate(
                          (_, i) => _items[i],
                          childCount: _items.length,
                        ),
                      )
                    : SliverList(
                        delegate: SliverChildBuilderDelegate(
                          (_, i) => Padding(
                            padding: const EdgeInsets.only(
                              bottom: TastySpacing.stackMd,
                            ),
                            child: _CategoryRow(item: _items[i]),
                          ),
                          childCount: _items.length,
                        ),
                      ),
              );
            },
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
        ],
      ),
    );
  }
}

/// One cuisine per row — the compact counterpart to the picture tile.
///
/// Same thumbnail, same destination; the name leads instead of sitting over
/// the photograph, so a long list can be scanned by reading rather than
/// looking.
class _CategoryRow extends StatelessWidget {
  const _CategoryRow({required this.item});
  final _CategoryItem item;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () => item.open(context),
        child: Padding(
          padding: const EdgeInsets.all(10),
          child: Row(
            children: [
              ClipRRect(
                borderRadius: TastyRadii.lgRadius,
                child: SizedBox(
                  width: 64,
                  height: 64,
                  child: TastyFoodImage(
                    path: item.image,
                    fit: BoxFit.cover,
                    errorBuilder: _imageFallback,
                  ),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            item.name,
                            style: text.titleSmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        if (item.trending) ...[
                          const SizedBox(width: 6),
                          Flexible(
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 8,
                                vertical: 2,
                              ),
                              decoration: BoxDecoration(
                                color: scheme.primaryContainer.withValues(
                                  alpha: 0.9,
                                ),
                                borderRadius: TastyRadii.fullRadius,
                              ),
                              child: Text(
                                tr('Trending'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.labelSmall?.copyWith(
                                  color: scheme.onPrimaryContainer,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                          ),
                        ],
                      ],
                    ),
                    const SizedBox(height: 2),
                    Text(
                      item.subtitle,
                      style: text.bodySmall?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
            ],
          ),
        ),
      ),
    );
  }
}

class _CategoryItem extends StatelessWidget {
  const _CategoryItem(
    this.name,
    this.image, {
    required this.tag,
    this.trending = false,
  });
  final String name;
  final String image;
  final String tag;
  final bool trending;

  /// How many of the restaurants that deliver here serve this cuisine,
  /// counted from the catalogue rather than a fixed figure.
  String get subtitle {
    final count = CustomerServices.instance.catalogue.forTag(tag).length;
    return count == 1
        ? tr('1 place')
        : tr('{count} places', {'count': count});
  }

  /// Opens the cuisine. Filters the catalogue by tag; with no match it falls
  /// back to the first restaurant rather than always Shawar’Mama.
  void open(BuildContext context) {
    HapticFeedback.selectionClick();
    final matches = CustomerServices.instance.catalogue.forTag(tag);
    final target =
        matches.isEmpty ? CustomerServices.instance.catalogue.restaurants.first : matches.first;
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => RestaurantDetailScreen(restaurant: target),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: Colors.transparent,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () => open(context),
        child: ClipRRect(
          borderRadius: TastyRadii.xlRadius,
          child: Stack(
            fit: StackFit.expand,
            children: [
              TastyFoodImage(path: 
                image,
                fit: BoxFit.cover,
                errorBuilder: _imageFallback,
              ),
              const DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    begin: Alignment.topCenter,
                    end: Alignment.bottomCenter,
                    colors: [Colors.transparent, Color(0xCC000000)],
                  ),
                ),
              ),
              if (trending)
                Positioned(
                  top: 12,
                  left: 12,
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 10,
                      vertical: 4,
                    ),
                    decoration: BoxDecoration(
                      color: scheme.primaryContainer.withValues(alpha: 0.9),
                      borderRadius: TastyRadii.fullRadius,
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(
                          Icons.local_fire_department,
                          color: scheme.onPrimaryContainer,
                          size: 14,
                        ),
                        const SizedBox(width: 4),
                        Text(
                          tr('Trending'),
                          style: text.labelSmall?.copyWith(
                            color: scheme.onPrimaryContainer,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              Positioned(
                left: 14,
                right: 14,
                bottom: 14,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      name,
                      style: text.titleMedium?.copyWith(color: Colors.white),
                    ),
                    Text(
                      subtitle,
                      style: text.labelMedium?.copyWith(
                        color: Colors.white.withValues(alpha: 0.85),
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

Widget _imageFallback(BuildContext _, Object _, StackTrace? _) => Container(
  color: const Color(0xFFE5E2E1),
  child: const Icon(Icons.broken_image_outlined, color: Color(0xFF877462)),
);
