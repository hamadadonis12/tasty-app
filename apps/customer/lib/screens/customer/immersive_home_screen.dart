import 'dart:ui';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/demo_mode.dart';

import '../../widgets/browse_layout_toggle.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../../widgets/tasty_density.dart';
import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import '../../models/restaurant.dart';
import '../../features/catalogue/catalogue_state_view.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../widgets/tasty_location_header.dart';
import 'category_restaurants_screen.dart';
import 'explore_categories_screen.dart';
import 'explore_tastylife_screen.dart';
import 'find_my_craving_screen.dart';
import 'kinshasa_luxe_screen.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../features/rewards/rewards_screen.dart';
import 'restaurant_detail_screen.dart';
import 'smart_search_screen.dart';
import '../../l10n/tr.dart';

/// `immersive_home_experience` from the Stitch reference.
///
/// Cinematic hero (photographic background + greeting + floating search +
/// live-ETA pill) → story-style promos → trending restaurants rail.
///
/// Set [hideBottomNav] when hosting inside a parent that supplies its own
/// nav (e.g. [HomeShell]).
class ImmersiveHomeScreen extends StatelessWidget {
  const ImmersiveHomeScreen({super.key, this.hideBottomNav = false});
  final bool hideBottomNav;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      body: CustomScrollView(
        slivers: [
          const SliverToBoxAdapter(child: TastyLocationHeader()),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackMd),
          ),
          SliverToBoxAdapter(
            child: _CinematicHero(
              onEtaTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const LiveTrackingScreen()),
              ),
              onSearchTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const SmartSearchScreen()),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackMd),
          ),
          const SliverToBoxAdapter(child: _HomeFilterChips()),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          SliverToBoxAdapter(
            child: _LoyaltyProgressCard(
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const CustomerRewardsScreen(),
                ),
              ),
            ),
          ),
          SliverToBoxAdapter(
            child: _FindMyCravingCard(
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const FindMyCravingScreen()),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          SliverToBoxAdapter(
            child: _PromoStories(
              onCategoryTap: (label, tags) => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => CategoryRestaurantsScreen(
                    categoryLabel: label,
                    tags: tags,
                  ),
                ),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          SliverToBoxAdapter(
            child: _SectionHeader(
              title: tr('Trending in Kinshasa'),
              onSeeAll: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const ExploreCategoriesScreen(),
                ),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackMd),
          ),
          const SliverToBoxAdapter(child: _TrendingRail()),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          // Editorial entry — TastyLife magazine
          SliverToBoxAdapter(
            child: _EditorialBanner(
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const ExploreTastyLifeScreen(),
                ),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          /*
           * "Order Again" is a claim about what this person has ordered.
           *
           * It used to render a seeded dish for everybody, including a guest
           * who has never placed an order - a stranger's past order presented
           * as theirs, with a Reorder button beside it. It now appears only
           * when the backend says this customer has a past order.
           */
          SliverToBoxAdapter(
            child: ListenableBuilder(
              listenable: Listenable.merge([
                CustomerServices.instance.session,
                CustomerServices.instance.orders,
              ]),
              builder: (context, _) {
                final previous = CustomerServices.instance.orders.past;

                if (!CustomerServices.instance.session.isAuthenticated ||
                    previous.isEmpty) {
                  return const SizedBox.shrink();
                }

                return Column(
                  children: [
                    _SectionHeader(
                      title: tr('Order Again'),
                      onSeeAll: () => Navigator.of(context).push(
                        MaterialPageRoute(
                          builder: (_) => const ExploreCategoriesScreen(),
                        ),
                      ),
                    ),
                    const SizedBox(height: TastySpacing.stackMd),
                    const _OrderAgainRow(),
                    const SizedBox(height: TastySpacing.sectionGap),
                  ],
                );
              },
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          SliverToBoxAdapter(
            child: _SectionHeader(
              title: tr('All Restaurants'),
              trailing: const BrowseLayoutToggle(),
              onSeeAll: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => const ExploreCategoriesScreen(),
                ),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackMd),
          ),
          const SliverToBoxAdapter(child: _AllRestaurantsList()),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          // Luxe upsell banner
          SliverToBoxAdapter(
            child: _LuxeBanner(
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const KinshasaLuxeScreen()),
              ),
            ),
          ),
          const SliverToBoxAdapter(child: SizedBox(height: 32)),
        ],
      ),
      bottomNavigationBar: hideBottomNav ? null : const _HomeBottomNav(),
    );
  }
}

class _CinematicHero extends StatelessWidget {
  const _CinematicHero({this.onEtaTap, this.onSearchTap});
  final VoidCallback? onEtaTap;
  final VoidCallback? onSearchTap;
  static const _bg =
      'https://lh3.googleusercontent.com/aida-public/AB6AXuBmzZCpCvxYbqwAACkJBHfHvdbmg4NoXiowAgxLUfaTLqrAJyo9L5mEY-x6Jf3JVoEVOD97kFBwtiZWBc5HkzXoHJz_VBj2RE3rjiJ6gehNFkCzRbUllmQ8RV69PvZLARYUPYMdJuASxphvgNzYeV2tC0pn6ZX5N0b7kUN3vkPW9IF5OTZ-jh6SZUX57VMHL9sC3DcvPkPvrlhi2evxkFDLIH1EyFThPBtufyY6tApEITw1R1ZAEexlwmEEzlNb_tjylTEOv0TiyxI';

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    // The hero is a fixed-ratio box with its greeting pinned to the bottom.
    // At a large text scale that block outgrew the box and painted over the
    // photograph and its own search field, so the box gets taller and the
    // decorative sub-line steps aside.
    final compact = isCompactLayout(context, MediaQuery.sizeOf(context).width);
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: ClipRRect(
        borderRadius: TastyRadii.xlRadius,
        child: AspectRatio(
          aspectRatio: compact ? 16 / 20 : 16 / 11,
          child: Stack(
            fit: StackFit.expand,
            children: [
              TastyFoodImage(
                path: _bg,
                fit: BoxFit.cover,
                errorBuilder: _imageFallback,
              ),
              const DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    begin: Alignment.topCenter,
                    end: Alignment.bottomCenter,
                    colors: [
                      Colors.transparent,
                      Color(0x33000000),
                      Color(0xB3000000),
                    ],
                  ),
                ),
              ),
              // Order pill, top-right - only while the customer has an order
              // on its way. It used to read "15 min" for everybody, a guest
              // included: an ETA for an order that did not exist.
              Positioned(
                top: 16,
                right: 16,
                child: ListenableBuilder(
                  listenable: AppState.instance,
                  builder: (context, _) =>
                      AppState.instance.session?.activeOrder == null
                      ? const SizedBox.shrink()
                      : GestureDetector(
                          key: const Key('home-active-order-pill'),
                          onTap: onEtaTap,
                          child: _GlassPanel(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 14,
                              vertical: 8,
                            ),
                            borderRadius: TastyRadii.fullRadius,
                            child: Row(
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Icon(
                                  Icons.pedal_bike,
                                  color: scheme.primaryContainer,
                                  size: 18,
                                ),
                                const SizedBox(width: 6),
                                Text(
                                  tr('Track order'),
                                  style: text.titleSmall?.copyWith(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                const SizedBox(width: 6),
                                Container(
                                  width: 8,
                                  height: 8,
                                  decoration: BoxDecoration(
                                    color: scheme.primaryContainer,
                                    shape: BoxShape.circle,
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                ),
              ),
              // Greeting + search at bottom
              Positioned(
                left: 20,
                right: 20,
                bottom: 18,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    // The signed-in customer's own first name, from the
                    // session; a guest is greeted without one.
                    ListenableBuilder(
                      listenable: AppState.instance,
                      builder: (context, _) => Text(
                        homeGreeting(
                          DateTime.now(),
                          AppState.instance.isAuthenticated
                              ? AppState.instance.firstName
                              : '',
                        ),
                        style: text.titleLarge?.copyWith(color: Colors.white),
                      ),
                    ),
                    if (!compact) ...[
                      const SizedBox(height: 6),
                      Text(
                        tr(
                          'Discover the finest culinary experiences in Kinshasa tonight.',
                        ),
                        style: text.bodyMedium?.copyWith(
                          color: Colors.white.withValues(alpha: 0.9),
                        ),
                      ),
                    ],
                    const SizedBox(height: TastySpacing.stackMd),
                    GestureDetector(
                      onTap: onSearchTap,
                      child: _GlassPanel(
                        padding: const EdgeInsets.fromLTRB(8, 6, 6, 6),
                        borderRadius: TastyRadii.fullRadius,
                        child: Row(
                          children: [
                            const SizedBox(width: 10),
                            Icon(
                              Icons.search,
                              color: scheme.onSurfaceVariant,
                              size: 22,
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: Text(
                                tr('Search burgers, shawarma, crêpes…'),
                                style: text.bodyMedium?.copyWith(
                                  color: scheme.onSurface.withValues(
                                    alpha: 0.65,
                                  ),
                                ),
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                            Container(
                              width: 36,
                              height: 36,
                              decoration: BoxDecoration(
                                color: scheme.primaryContainer,
                                shape: BoxShape.circle,
                                boxShadow: TastyShadows.glow,
                              ),
                              child: Icon(
                                Icons.tune,
                                color: scheme.onPrimaryContainer,
                                size: 18,
                              ),
                            ),
                          ],
                        ),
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

class _PromoStories extends StatelessWidget {
  const _PromoStories({required this.onCategoryTap});

  /// Fired with (label, tags) when a category circle is tapped.
  final void Function(String label, List<String> tags) onCategoryTap;

  /// Each circle is a discoverable cuisine / mood. The `tags` list is what
  /// CategoryRestaurantsScreen filters against. "50% Off" routes the user
  /// to budget restaurants by matching the `cheap`/`comfort` tags.
  static const _items = <_PromoItem>[
    _PromoItem(
      'Burgers',
      'assets/restaurants/cheese-burger.jpg',
      true,
      tags: ['burgers', 'wings'],
    ),
    _PromoItem(
      'Shawarma',
      'assets/restaurants/plateau-mix-shawarma.jpg',
      false,
      tags: ['shawarma', 'grills'],
    ),
    _PromoItem(
      'Salads',
      'assets/restaurants/buffalo-chicken-salad.jpg',
      true,
      tags: ['salads', 'burgers'],
    ),
    _PromoItem(
      'Desserts',
      'assets/restaurants/tacos-glaces.jpg',
      false,
      tags: ['dessert', 'cafe'],
    ),
    _PromoItem(
      'Crêpes',
      'assets/restaurants/crepe-au-chocolat.jpg',
      true,
      tags: ['crepes', 'waffles'],
    ),
  ];

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return SizedBox(
      height: 110,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(
          horizontal: TastySpacing.marginPage,
        ),
        itemBuilder: (_, i) {
          final p = _items[i];
          return GestureDetector(
            onTap: () {
              HapticFeedback.selectionClick();
              onCategoryTap(p.label, p.tags);
            },
            child: Column(
              children: [
                Container(
                  padding: const EdgeInsets.all(2),
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: p.featured
                        ? LinearGradient(
                            begin: Alignment.topRight,
                            end: Alignment.bottomLeft,
                            colors: [scheme.primaryContainer, scheme.primary],
                          )
                        : null,
                    color: p.featured ? null : scheme.outlineVariant,
                  ),
                  child: Container(
                    padding: const EdgeInsets.all(2),
                    decoration: BoxDecoration(
                      color: scheme.surfaceContainerLowest,
                      shape: BoxShape.circle,
                    ),
                    child: ClipOval(
                      child: SizedBox(
                        width: 72,
                        height: 72,
                        child: TastyFoodImage(
                          path: p.image,
                          fit: BoxFit.cover,
                          errorBuilder: _imageFallback,
                        ),
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: TastySpacing.stackSm),
                Text(p.label, style: text.labelMedium),
              ],
            ),
          );
        },
        separatorBuilder: (_, _) =>
            const SizedBox(width: TastySpacing.gutterCard),
        itemCount: _items.length,
      ),
    );
  }
}

class _PromoItem {
  const _PromoItem(this.label, this.image, this.featured, {required this.tags});
  final String label;
  final String image;
  final bool featured;
  final List<String> tags;
}

class _SectionHeader extends StatelessWidget {
  const _SectionHeader({
    required this.title,
    required this.onSeeAll,
    this.trailing,
  });
  final String title;
  final VoidCallback onSeeAll;

  /// Optional control shown before the "See All" link.
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final seeAll = GestureDetector(
      onTap: onSeeAll,
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            tr('See All'),
            style: text.labelMedium?.copyWith(color: scheme.primary),
          ),
          Icon(Icons.chevron_right, color: scheme.primary, size: 18),
        ],
      ),
    );

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final compact = isCompactLayout(
            context,
            constraints.maxWidth + TastySpacing.marginPage * 2,
          );
          // Stacked when the type is large: side by side, the heading was left
          // with so little width that "All Restaurants" broke mid-word.
          if (compact) {
            return Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(title, style: text.titleMedium),
                const SizedBox(height: 4),
                Row(
                  children: [
                    if (trailing != null) ...[
                      trailing!,
                      const SizedBox(width: TastySpacing.stackSm),
                    ],
                    seeAll,
                  ],
                ),
              ],
            );
          }
          return Row(
            children: [
              Expanded(child: Text(title, style: text.titleMedium)),
              if (trailing != null) ...[
                trailing!,
                const SizedBox(width: TastySpacing.stackSm),
              ],
              seeAll,
            ],
          );
        },
      ),
    );
  }
}

/// Toters-style quick filters under the search. Tapping one jumps into the
/// browsable category/explore screen (in-place filtering would need the home
/// to be stateful; navigation keeps it a clean StatelessWidget).
class _HomeFilterChips extends StatelessWidget {
  const _HomeFilterChips();
  static const _filters = ['Offers', 'Free Delivery', 'Top Rated', 'New'];

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return SizedBox(
      height: 40,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(
          horizontal: TastySpacing.marginPage,
        ),
        itemCount: _filters.length,
        separatorBuilder: (_, _) => const SizedBox(width: 8),
        itemBuilder: (context, i) => ActionChip(
          label: Text(_filters[i]),
          labelStyle: text.labelLarge?.copyWith(color: scheme.onSurface),
          backgroundColor: scheme.surfaceContainerLow,
          side: BorderSide(color: scheme.outlineVariant),
          shape: const StadiumBorder(),
          onPressed: () {
            HapticFeedback.selectionClick();
            Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => const ExploreCategoriesScreen(),
              ),
            );
          },
        ),
      ),
    );
  }
}

/// The signed-in customer's points, as the backend counts them
/// (`GET /customer/loyalty`, held on the session).
///
/// Nothing at all for a guest, or while the balance has not arrived: a tier
/// and a points total shown to somebody without an account is a claim about
/// an account they do not have. The API has no tiers, so none is shown.
class _LoyaltyProgressCard extends StatelessWidget {
  const _LoyaltyProgressCard({required this.onTap});
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableBuilder(
      listenable: AppState.instance,
      builder: (context, _) {
        final state = AppState.instance;
        final balance = state.isAuthenticated
            ? state.session?.loyaltyBalance
            : null;
        if (balance == null) return const SizedBox.shrink();
        return Padding(
          padding: const EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            0,
            TastySpacing.marginPage,
            TastySpacing.sectionGap,
          ),
          child: Material(
            key: const Key('home-loyalty-card'),
            color: Colors.transparent,
            borderRadius: TastyRadii.xlRadius,
            child: InkWell(
              borderRadius: TastyRadii.xlRadius,
              onTap: () {
                HapticFeedback.lightImpact();
                onTap();
              },
              child: Container(
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: scheme.surfaceContainerLowest,
                  borderRadius: TastyRadii.xlRadius,
                  boxShadow: TastyShadows.ambient,
                  border: Border.all(
                    color: scheme.primary.withValues(alpha: 0.25),
                  ),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    // Label and points move onto separate lines rather than
                    // being clipped at a large text scale.
                    LayoutBuilder(
                      builder: (context, tier) {
                        final compact = isCompactLayout(
                          context,
                          tier.maxWidth + TastySpacing.marginPage * 2,
                        );
                        final label = Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Icon(
                              Icons.workspace_premium,
                              color: scheme.primary,
                              size: 20,
                            ),
                            const SizedBox(width: 8),
                            Flexible(
                              child: Text(
                                tr('TastyLife member'),
                                style: text.titleSmall,
                              ),
                            ),
                          ],
                        );
                        final points = Text(
                          tr('{pts} pts', {'pts': balance.points}),
                          style: text.titleSmall?.copyWith(
                            color: scheme.primary,
                          ),
                        );
                        if (compact) {
                          return Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              label,
                              const SizedBox(height: 2),
                              points,
                            ],
                          );
                        }
                        return Row(
                          children: [
                            Flexible(child: label),
                            const SizedBox(width: 8),
                            const Spacer(),
                            points,
                          ],
                        );
                      },
                    ),
                    const SizedBox(height: 8),
                    Text(
                      tr('Worth {valueCentimes} off your next order', {
                        'valueCentimes': formatFc(balance.valueCentimes ~/ 100),
                      }),
                      style: text.labelMedium?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }
}

/// Full vertical list of every restaurant in the catalogue (Toters' "All
/// Stores"). Each row opens the real [RestaurantDetailScreen] for that store.
class _AllRestaurantsList extends StatelessWidget {
  const _AllRestaurantsList();

  @override
  Widget build(BuildContext context) {
    final catalogue = CustomerServices.instance.catalogue;

    return ListenableBuilder(
      // Both: the layout preference is local, the restaurants are the
      // backend's answer for wherever the customer currently is.
      listenable: Listenable.merge([AppState.instance, catalogue]),
      builder: (context, _) {
        final asCards =
            AppState.instance.restaurantLayout == RestaurantListLayout.card;

        final state = CatalogueStateView(catalogue: catalogue);

        if (state.isNotShowingList) {
          return Padding(
            padding: const EdgeInsets.symmetric(
              horizontal: TastySpacing.marginPage,
            ),
            child: state.build(context),
          );
        }

        return Padding(
          padding: const EdgeInsets.symmetric(
            horizontal: TastySpacing.marginPage,
          ),
          child: Column(
            children: [
              for (final r in catalogue.restaurants) ...[
                if (asCards)
                  _RestaurantWideCard(restaurant: r)
                else
                  _RestaurantRow(restaurant: r),
                const SizedBox(height: TastySpacing.gutterCard),
              ],
            ],
          ),
        );
      },
    );
  }
}

/// Full-width photo card — the roomier of the two restaurant layouts.
///
/// The photo carries the favourite control; the details beneath lead with the
/// official logo, exactly as the compact row does, so a storefront reads the
/// same in either view.
class _RestaurantWideCard extends StatelessWidget {
  const _RestaurantWideCard({required this.restaurant});
  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: Colors.transparent,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () {
          HapticFeedback.lightImpact();
          Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) => RestaurantDetailScreen(restaurant: restaurant),
            ),
          );
        },
        child: Container(
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.xlRadius,
            boxShadow: TastyShadows.ambient,
          ),
          clipBehavior: Clip.antiAlias,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              AspectRatio(
                aspectRatio: 16 / 9,
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    TastyFoodImage(
                      path: restaurant.heroImage,
                      fit: BoxFit.cover,
                      errorBuilder: _imageFallback,
                    ),
                    Positioned(
                      top: 8,
                      right: 8,
                      child: ListenableBuilder(
                        listenable: CartController.instance,
                        builder: (context, _) {
                          final fav = CartController.instance.isFavorite(
                            restaurant.id,
                          );
                          return Material(
                            color: Colors.black.withValues(alpha: 0.35),
                            shape: const CircleBorder(),
                            child: InkWell(
                              customBorder: const CircleBorder(),
                              onTap: () {
                                HapticFeedback.lightImpact();
                                CartController.instance.toggleFavorite(
                                  restaurant.id,
                                );
                              },
                              child: Padding(
                                padding: const EdgeInsets.all(8),
                                child: Icon(
                                  fav ? Icons.favorite : Icons.favorite_border,
                                  color: fav
                                      ? TastyColors.brandOrange
                                      : Colors.white,
                                  size: 18,
                                ),
                              ),
                            ),
                          );
                        },
                      ),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(TastySpacing.stackMd),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    RestaurantLogoBadge(
                      restaurantId: restaurant.assetKey ?? restaurant.id,
                      restaurantName: restaurant.name,
                      size: 48,
                    ),
                    const SizedBox(width: TastySpacing.stackSm),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            restaurant.name,
                            style: text.titleSmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                          Text(
                            '${restaurant.cuisine} · ${restaurant.district}',
                            style: text.bodySmall?.copyWith(
                              color: scheme.onSurfaceVariant,
                            ),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                          const SizedBox(height: 4),
                          Row(
                            children: [
                              Icon(
                                Icons.star_rounded,
                                size: 16,
                                color: scheme.primary,
                              ),
                              const SizedBox(width: 4),
                              Text(
                                '${restaurant.rating}',
                                style: text.labelMedium,
                              ),
                              const SizedBox(width: TastySpacing.stackSm),
                              Flexible(
                                child: Text(
                                  restaurant.etaRange,
                                  style: text.labelMedium,
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis,
                                ),
                              ),
                              const SizedBox(width: TastySpacing.stackSm),
                              Text(
                                restaurant.priceLevel,
                                style: text.labelMedium?.copyWith(
                                  color: scheme.primary,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ],
                          ),
                        ],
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

class _RestaurantRow extends StatelessWidget {
  const _RestaurantRow({required this.restaurant});
  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      color: Colors.transparent,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () {
          HapticFeedback.lightImpact();
          Navigator.of(context).push(
            MaterialPageRoute(
              builder: (_) => RestaurantDetailScreen(restaurant: restaurant),
            ),
          );
        },
        child: Container(
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.xlRadius,
            boxShadow: TastyShadows.ambient,
          ),
          padding: const EdgeInsets.all(10),
          child: LayoutBuilder(
            builder: (context, constraints) =>
                isCompactLayout(
                  context,
                  constraints.maxWidth + TastySpacing.marginPage * 2,
                )
                ? _stacked(context, scheme, text)
                : _sideBySide(context, scheme, text),
          ),
        ),
      ),
    );
  }

  /// Rating + ETA, as one line.
  Widget _stats(ColorScheme scheme, TextTheme text) => Row(
    children: [
      Icon(Icons.star_rounded, size: 14, color: scheme.primary),
      const SizedBox(width: 2),
      Text('${restaurant.rating}', style: text.labelMedium),
      const SizedBox(width: 10),
      Icon(Icons.pedal_bike, size: 14, color: scheme.onSurfaceVariant),
      const SizedBox(width: 2),
      Flexible(
        child: Text(
          restaurant.etaRange,
          style: text.labelMedium,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
      ),
    ],
  );

  /// Photo | details | logo + price. The usual phone layout.
  Widget _sideBySide(BuildContext context, ColorScheme scheme, TextTheme text) {
    return Row(
      children: [
        // The storefront leads with its own logo rather than a dish photo:
        // this is a list of restaurants, so the mark is the thing being
        // recognised.
        RestaurantLogoBadge(
          restaurantId: restaurant.assetKey ?? restaurant.id,
          restaurantName: restaurant.name,
          size: 64,
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(restaurant.name, style: text.titleSmall),
              const SizedBox(height: 2),
              Text(
                '${restaurant.cuisine} · ${restaurant.district}',
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
              const SizedBox(height: 6),
              _stats(scheme, text),
            ],
          ),
        ),
        const SizedBox(width: TastySpacing.stackSm),
        Text(
          restaurant.priceLevel,
          style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
        ),
        Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
      ],
    );
  }

  /// Photo on top, then the details full-width, with the logo and price tier
  /// on the trailing edge of the last row.
  ///
  /// Used on a narrow screen at a large text scale, where the side-by-side
  /// layout left the name about four characters wide and broke "Burger Lab"
  /// one letter per line.
  Widget _stacked(BuildContext context, ColorScheme scheme, TextTheme text) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            RestaurantLogoBadge(
              restaurantId: restaurant.assetKey ?? restaurant.id,
              restaurantName: restaurant.name,
              size: 64,
            ),
            const SizedBox(width: 12),
            // Full width beside the mark, so the name is never broken
            // mid-word at a large text scale.
            Expanded(child: Text(restaurant.name, style: text.titleSmall)),
          ],
        ),
        const SizedBox(height: 6),
        Text(
          '${restaurant.cuisine} · ${restaurant.district}',
          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
        ),
        const SizedBox(height: 8),
        Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Expanded(child: _stats(scheme, text)),
            const SizedBox(width: TastySpacing.stackSm),
            Text(
              restaurant.priceLevel,
              style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ],
        ),
      ],
    );
  }
}

class _TrendingRail extends StatelessWidget {
  const _TrendingRail();

  /// The restaurants that can actually reach the customer.
  ///
  /// Built from the backend's answer rather than a bundled list: a rail of
  /// restaurants that do not deliver to somebody is worse than an empty one.
  List<Restaurant> get _restaurants =>
      CustomerServices.instance.catalogue.restaurants;

  @override
  Widget build(BuildContext context) {
    // Grows with the customer's text scaling: the details below the photo
    // need more room at a larger size, and the rail is a fixed height.
    final scale = textScaleOf(context).clamp(1.0, 2.0);
    return SizedBox(
      height: 276 + (scale - 1.0) * 120,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(
          horizontal: TastySpacing.marginPage,
        ),
        itemBuilder: (_, i) {
          final restaurant = _restaurants[i];
          return SizedBox(
            width: 260,
            child: GestureDetector(
              onTap: () {
                HapticFeedback.selectionClick();
                Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) =>
                        RestaurantDetailScreen(restaurant: restaurant),
                  ),
                );
              },
              child: _RestaurantCard(restaurant: restaurant),
            ),
          );
        },
        separatorBuilder: (_, _) =>
            const SizedBox(width: TastySpacing.gutterCard),
        itemCount: _restaurants.length,
      ),
    );
  }
}

/// HungerStation-style "Find My Craving" entry. Tappable card with a
/// gradient hook and the magic-wand emoji. Lives between the hero and
/// the promo stories so it's impossible to miss.
class _FindMyCravingCard extends StatelessWidget {
  const _FindMyCravingCard({required this.onTap});
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: Material(
        borderRadius: TastyRadii.xlRadius,
        color: Colors.transparent,
        child: InkWell(
          borderRadius: TastyRadii.xlRadius,
          onTap: () {
            HapticFeedback.mediumImpact();
            onTap();
          },
          child: Container(
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              gradient: LinearGradient(
                colors: [scheme.primary, scheme.primaryContainer],
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
              ),
              borderRadius: TastyRadii.xlRadius,
              boxShadow: TastyShadows.glow,
            ),
            child: Row(
              children: [
                Container(
                  width: 52,
                  height: 52,
                  alignment: Alignment.center,
                  decoration: BoxDecoration(
                    color: Colors.white.withValues(alpha: 0.25),
                    shape: BoxShape.circle,
                  ),
                  child: const Text('🪄', style: TextStyle(fontSize: 28)),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Find My Craving'),
                        style: text.titleMedium?.copyWith(
                          color: scheme.onPrimary,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        tr('AI picks 5 dishes that match your mood right now.'),
                        style: text.bodySmall?.copyWith(
                          color: scheme.onPrimary.withValues(alpha: 0.85),
                        ),
                      ),
                    ],
                  ),
                ),
                Icon(Icons.chevron_right, color: scheme.onPrimary),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _RestaurantCard extends StatelessWidget {
  const _RestaurantCard({required this.restaurant});

  final Restaurant restaurant;

  String get name => restaurant.name;
  String get cuisine => '${restaurant.cuisine} · ${restaurant.district}';
  String get eta => restaurant.etaRange;
  String get price => restaurant.priceLevel;
  double get rating => restaurant.rating;
  String get image => restaurant.heroImage;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          // Expanded, not a fixed AspectRatio: the card lives in a
          // fixed-height rail, so the photo has to give way when the details
          // below need another line. With the ratio pinned, a two-line cuisine
          // pushed the card past the rail and painted the overflow stripes.
          Expanded(
            child: ClipRRect(
              borderRadius: const BorderRadius.vertical(
                top: Radius.circular(TastyRadii.xl),
              ),
              child: Stack(
                fit: StackFit.expand,
                children: [
                  TastyFoodImage(
                    path: image,
                    fit: BoxFit.cover,
                    errorBuilder: _imageFallback,
                  ),
                  Positioned(
                    top: 8,
                    right: 8,
                    child: ListenableBuilder(
                      listenable: CartController.instance,
                      builder: (context, _) {
                        // Keyed by the stable id, never the display name: the
                        // official names carry typographic apostrophes and a
                        // rename must not silently drop a favourite.
                        final fav = CartController.instance.isFavorite(
                          restaurant.id,
                        );
                        return Material(
                          color: Colors.black.withValues(alpha: 0.35),
                          shape: const CircleBorder(),
                          child: InkWell(
                            customBorder: const CircleBorder(),
                            onTap: () {
                              HapticFeedback.lightImpact();
                              CartController.instance.toggleFavorite(
                                restaurant.id,
                              );
                              ScaffoldMessenger.of(context).showSnackBar(
                                SnackBar(
                                  content: Text(
                                    fav
                                        ? tr('Removed {name} from favourites', {
                                            'name': name,
                                          })
                                        : tr('Added {name} to favourites', {
                                            'name': name,
                                          }),
                                  ),
                                  behavior: SnackBarBehavior.floating,
                                  duration: const Duration(seconds: 2),
                                ),
                              );
                            },
                            child: Padding(
                              padding: const EdgeInsets.all(8),
                              child: Icon(
                                fav ? Icons.favorite : Icons.favorite_border,
                                color: fav
                                    ? TastyColors.brandOrange
                                    : Colors.white,
                                size: 18,
                              ),
                            ),
                          ),
                        );
                      },
                    ),
                  ),
                ],
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            // The official logo leads the details, with the price tier closing
            // the line. The favourite button stays on the photo above, so the
            // three never meet.
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                RestaurantLogoBadge(
                  restaurantId: restaurant.assetKey ?? restaurant.id,
                  restaurantName: name,
                ),
                const SizedBox(width: TastySpacing.stackSm),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        name,
                        style: text.titleSmall,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                      Text(
                        cuisine,
                        style: text.bodySmall,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                      const SizedBox(height: 4),
                      Row(
                        children: [
                          Icon(
                            Icons.star_rounded,
                            size: 16,
                            color: scheme.primary,
                          ),
                          const SizedBox(width: 4),
                          Text('$rating', style: text.labelMedium),
                          const SizedBox(width: TastySpacing.stackSm),
                          Flexible(
                            child: Text(
                              eta,
                              style: text.labelMedium,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                          const SizedBox(width: TastySpacing.stackSm),
                          Text(
                            price,
                            style: text.labelMedium?.copyWith(
                              color: scheme.primary,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _OrderAgainRow extends StatelessWidget {
  const _OrderAgainRow();
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: Container(
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: TastyRadii.xlRadius,
          boxShadow: TastyShadows.ambient,
        ),
        child: LayoutBuilder(
          builder: (context, constraints) {
            // Stacks when the type is large: side by side, the dish and
            // restaurant names were left a few characters wide and broke one
            // letter per line.
            final compact = isCompactLayout(
              context,
              constraints.maxWidth + TastySpacing.marginPage * 2,
            );
            final thumb = ClipRRect(
              borderRadius: TastyRadii.mdRadius,
              child: SizedBox(
                width: 56,
                height: 56,
                child: TastyFoodImage(
                  path: 'assets/restaurants/crispy-chicken-burger.jpg',
                  fit: BoxFit.cover,
                  errorBuilder: _imageFallback,
                ),
              ),
            );
            final dish = Text('Plateau mix shawarma', style: text.titleSmall);
            final from = Text('From Shawar’Mama', style: text.bodySmall);
            final details = Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [dish, from],
            );
            final reorder = FilledButton.tonal(
              onPressed: () {
                HapticFeedback.mediumImpact();

                // Whatever serves the customer now, not a storefront named in
                // the source. A reorder button that opens a restaurant which
                // cannot reach them is a dead end.
                final nearby = CustomerServices.instance.catalogue.restaurants;
                if (nearby.isEmpty) return;

                Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) =>
                        RestaurantDetailScreen(restaurant: nearby.first),
                  ),
                );
              },
              style: FilledButton.styleFrom(
                minimumSize: const Size(0, 36),
                padding: const EdgeInsets.symmetric(horizontal: 16),
                backgroundColor: scheme.primaryContainer,
                foregroundColor: scheme.onPrimaryContainer,
              ),
              child: Text(tr('Reorder')),
            );

            if (compact) {
              // The restaurant line gets the card's full width: beside the
              // thumbnail it was narrower than the name itself, so the name
              // broke mid-word.
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      thumb,
                      const SizedBox(width: TastySpacing.stackMd),
                      Expanded(child: dish),
                    ],
                  ),
                  const SizedBox(height: 4),
                  from,
                  const SizedBox(height: 10),
                  reorder,
                ],
              );
            }
            return Row(
              children: [
                thumb,
                const SizedBox(width: TastySpacing.stackMd),
                Expanded(child: details),
                reorder,
              ],
            );
          },
        ),
      ),
    );
  }
}

class _HomeBottomNav extends StatelessWidget {
  const _HomeBottomNav();
  @override
  Widget build(BuildContext context) {
    return NavigationBar(
      selectedIndex: 0,
      // This bar only renders when the screen is shown standalone (the
      // gallery); inside the app HomeShell owns navigation. Explain rather
      // than sit dead.
      onDestinationSelected: (_) =>
          DemoMode.explain(context, tr('Tab navigation from this preview')),
      destinations: [
        NavigationDestination(
          icon: Icon(Icons.home_outlined),
          selectedIcon: Icon(Icons.home),
          label: tr('Home'),
        ),
        NavigationDestination(
          icon: Icon(Icons.explore_outlined),
          selectedIcon: Icon(Icons.explore),
          label: tr('Discover'),
        ),
        NavigationDestination(
          icon: Icon(Icons.receipt_long_outlined),
          selectedIcon: Icon(Icons.receipt_long),
          label: tr('Orders'),
        ),
        NavigationDestination(
          icon: Icon(Icons.person_outline),
          selectedIcon: Icon(Icons.person),
          label: tr('Profile'),
        ),
      ],
    );
  }
}

class _GlassPanel extends StatelessWidget {
  const _GlassPanel({
    required this.child,
    this.padding = EdgeInsets.zero,
    this.borderRadius = TastyRadii.fullRadius,
  });
  final Widget child;
  final EdgeInsetsGeometry padding;
  final BorderRadius borderRadius;
  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: borderRadius,
      child: BackdropFilter(
        filter: ImageFilter.blur(sigmaX: 20, sigmaY: 20),
        child: Container(
          padding: padding,
          decoration: BoxDecoration(
            color: Colors.white.withValues(alpha: 0.7),
            borderRadius: borderRadius,
            border: Border.all(color: Colors.white.withValues(alpha: 0.25)),
          ),
          child: child,
        ),
      ),
    );
  }
}

Widget _imageFallback(BuildContext _, Object _, StackTrace? _) => Container(
  color: const Color(0xFFE5E2E1),
  child: const Icon(Icons.broken_image_outlined, color: Color(0xFF877462)),
);

class _EditorialBanner extends StatelessWidget {
  const _EditorialBanner({required this.onTap});
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        child: InkWell(
          borderRadius: TastyRadii.xlRadius,
          onTap: onTap,
          child: Container(
            decoration: BoxDecoration(
              borderRadius: TastyRadii.xlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Row(
              children: [
                ClipRRect(
                  borderRadius: const BorderRadius.horizontal(
                    left: Radius.circular(TastyRadii.xl),
                  ),
                  child: SizedBox(
                    width: 110,
                    height: 110,
                    child: TastyFoodImage(
                      path: 'assets/restaurants/cheese-burger-ek.jpg',
                      fit: BoxFit.cover,
                      errorBuilder: _imageFallback,
                    ),
                  ),
                ),
                Expanded(
                  child: Padding(
                    padding: const EdgeInsets.all(TastySpacing.stackMd),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'TASTYLIFE · THE ISSUE',
                          style: text.labelSmall?.copyWith(
                            color: scheme.primary,
                            letterSpacing: 1.4,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          tr('Eat Like a Local'),
                          style: text.titleMedium?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          tr(
                            "Weekly editorial guide to Kinshasa's living kitchens.",
                          ),
                          style: text.bodySmall?.copyWith(
                            color: scheme.onSurfaceVariant,
                          ),
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ],
                    ),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.only(right: 12),
                  child: Icon(
                    Icons.chevron_right,
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _LuxeBanner extends StatelessWidget {
  const _LuxeBanner({required this.onTap});
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: Material(
        color: TastyColors.brandInk,
        borderRadius: TastyRadii.xlRadius,
        child: InkWell(
          borderRadius: TastyRadii.xlRadius,
          onTap: onTap,
          child: Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              borderRadius: TastyRadii.xlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Row(
              children: [
                Container(
                  width: 44,
                  height: 44,
                  decoration: BoxDecoration(
                    color: TastyColors.brandOrange,
                    shape: BoxShape.circle,
                    boxShadow: TastyShadows.glow,
                  ),
                  child: const Icon(Icons.diamond, color: TastyColors.brandInk),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        'TASTYLIFE LUXE',
                        style: text.labelSmall?.copyWith(
                          color: TastyColors.brandOrange,
                          letterSpacing: 2,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        tr('Try 30 days free →'),
                        style: text.titleMedium?.copyWith(color: Colors.white),
                      ),
                      Text(
                        tr("Priority queue, chef's tables, 24/7 concierge."),
                        style: text.bodySmall?.copyWith(
                          color: Colors.white.withValues(alpha: 0.65),
                        ),
                      ),
                    ],
                  ),
                ),
                Icon(
                  Icons.chevron_right,
                  color: Colors.white.withValues(alpha: 0.75),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// The home hero's greeting for the time of day, with [firstName] when there
/// is one. A guest has no name, so is greeted without one rather than by
/// somebody else's.
@visibleForTesting
String homeGreeting(DateTime now, String firstName) {
  // Late-night orders (before 5) are still the evening, not the morning.
  final greeting = now.hour < 5
      ? tr('Good evening')
      : now.hour < 12
      ? tr('Good morning')
      : now.hour < 18
      ? tr('Good afternoon')
      : tr('Good evening');
  final name = firstName.trim();
  return name.isEmpty
      ? greeting
      : tr('{greeting}, {name}', {'greeting': greeting, 'name': name});
}
