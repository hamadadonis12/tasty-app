import 'dart:async';
import 'dart:ui';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/shell_insets.dart';
import '../../widgets/browse_layout_toggle.dart';
import '../../widgets/filter_chips.dart';
import '../../widgets/placeholder_list.dart';
import '../../widgets/restaurant_row.dart';
import '../../widgets/tasty_density.dart';
import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';

import '../../models/restaurant.dart';
import '../../features/catalogue/city_clock.dart';
import '../../features/ads/home_ads.dart';
import '../../features/catalogue/catalogue_state_view.dart';
import '../../features/session/customer_services.dart';
import '../../features/session/customer_session.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../domain/models/order_models.dart';
import '../../widgets/tasty_location_header.dart';
import 'category_restaurants_screen.dart';
import '../../features/tracking/live_tracking_screen.dart';
import '../../features/rewards/rewards_screen.dart';
import 'home_personal_sections.dart';
import '../../services/remote_config.dart';
import '../../widgets/remote_config_gate.dart';
import 'find_my_craving_screen.dart';
import 'smart_search_screen.dart';
import '../../widgets/listenable_selector.dart';
import '../../l10n/tr.dart';

/// `immersive_home_experience` from the Stitch reference.
///
/// Address bar → cinematic hero (greeting + search + live-order pill) →
/// carousel → cuisine circles → Order again → every restaurant, with real
/// filter chips (HungerStation plan F10).
///
/// Hosted by [HomeShell], which owns the bottom navigation.
class ImmersiveHomeScreen extends StatefulWidget {
  const ImmersiveHomeScreen({super.key});

  @override
  State<ImmersiveHomeScreen> createState() => _ImmersiveHomeScreenState();
}

class _ImmersiveHomeScreenState extends State<ImmersiveHomeScreen> {
  // The console can reorder the Home rows; a new answer redraws Home.
  final RemoteConfigController? _config = RemoteConfigGate.shared;

  void _configChanged() {
    if (mounted) setState(() {});
  }

  @override
  void initState() {
    super.initState();
    _config?.addListener(_configChanged);
  }

  @override
  void dispose() {
    _config?.removeListener(_configChanged);
    super.dispose();
  }

  /// A pull to refresh is in flight: the list stays on screen with a thin
  /// line over it (HungerStation plan F8, motion rule 4).
  bool _refreshing = false;

  Future<void> _refresh() async {
    setState(() => _refreshing = true);
    try {
      // The restaurants and their menus, the Offers list, "Your usual" and
      // the promoted banners, all at once.
      final ads = CustomerServices.instance.ads;
      await Future.wait<void>([
        refreshHome(),
        if (ads != null) ads.load(),
      ]);
    } finally {
      if (mounted) setState(() => _refreshing = false);
    }
  }

  /// The keys the console knows (ClientConfig::HOME_ROWS on the server),
  /// in the app's own order.
  static const _defaultRows = ['banners', 'recent_searches', 'your_usual', 'offers', 'points', 'cuisines', 'picked_for_you', 'order_again'];

  List<Widget> _orderedRows(BuildContext context) {
    final keys = RemoteConfigGate.shared?.current?.homeRows ?? _defaultRows;
    return [
      for (final key in keys) ...?_row(context, key),
    ];
  }

  /// One Home row, with the space under it; null for a key this version of
  /// the app does not know.
  List<Widget>? _row(BuildContext context, String key) => switch (key) {
        // Promoted banners (owner request, like HungerStation), each marked
        // "Ad"; nothing when there are none for this address.
        'banners' => const [SliverToBoxAdapter(child: HomeAdCarousel())],
        // The personal part of Home (customer app "Browse & menu"), each
        // hidden when it has nothing true to show. Built in
        // home_personal_sections.dart.
        'recent_searches' => const [SliverToBoxAdapter(child: HomeRecentSearches())],
        'your_usual' => const [SliverToBoxAdapter(child: HomeYourUsual())],
        'offers' => const [SliverToBoxAdapter(child: HomeOffersRow())],
        // The points balance and the restaurants the catalogue marks
        // promoted (plan F9).
        'points' => [
            SliverToBoxAdapter(
              child: _PromoCarousel(
                onPointsTap: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const CustomerRewardsScreen()),
                ),
              ),
            ),
            const SliverToBoxAdapter(child: SizedBox(height: TastySpacing.stackLg)),
          ],
        'cuisines' => [
            SliverToBoxAdapter(
              child: _PromoStories(
                onCategoryTap: (label, tags) => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => CategoryRestaurantsScreen(categoryLabel: label, tags: tags)),
                ),
              ),
            ),
            const SliverToBoxAdapter(child: SizedBox(height: TastySpacing.stackLg)),
          ],
        // Promoted restaurants from the ads, each marked "Ad"; nothing when
        // none.
        'picked_for_you' => [
            SliverToBoxAdapter(
              child: PickedForYouRow(
                header: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                  child: Text(tr('Picked for you'), style: Theme.of(context).textTheme.titleMedium),
                ),
              ),
            ),
          ],
        // Only delivered orders (TL-060), up to ten, one per restaurant
        // (plan F7), for a signed-in customer; nothing at all otherwise.
        'order_again' => const [SliverToBoxAdapter(child: HomeOrderAgain())],
        _ => null,
      };

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    // HungerStation plan F10: the first restaurant within about one screen.
    // Address bar, search, carousel (with the points), cuisine circles,
    // Order again, then the restaurants. "Find My Craving" lives in search
    // now, and the "Delivering to you" rail repeated the list below it.
    return Scaffold(
      backgroundColor: scheme.surface,
      // Pull down to read the restaurants and their state again (customer
      // app audit P0 item 2).
      body: RefreshIndicator(
        key: const Key('home-refresh'),
        onRefresh: _refresh,
        child: CustomScrollView(
        // Scrollable even when the content is short, so a pull always works.
        physics: const AlwaysScrollableScrollPhysics(),
        slivers: [
          const SliverToBoxAdapter(child: TastyLocationHeader()),
          // Also while the list kept from before is on screen and the new one
          // is read (close-out). Always the same height: nothing moves.
          SliverToBoxAdapter(
            child: ListenableBuilder(
              listenable: CustomerServices.instance.session,
              builder: (context, _) => SizedBox(
                height: 2,
                child: _refreshing || CustomerServices.instance.session.isRefreshingKeptList
                    ? const LinearProgressIndicator(key: Key('home-refreshing'), minHeight: 2)
                    : null,
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackMd - 2),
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
          // The rows between the search and the restaurant list, in the
          // order the team set on the console (Marketing, "Customer app Home,
          // in order"); a row switched off there is not shown. Without an
          // answer from the server, the app's own order below. Each row still
          // hides itself when it has nothing true to show.
          ..._orderedRows(context),
          SliverToBoxAdapter(
            child: _SectionHeader(
              title: tr('All Restaurants'),
              trailing: const BrowseLayoutToggle(),
              onSeeAll: () => Navigator.of(context).push(
                MaterialPageRoute(
                  builder: (_) => CategoryRestaurantsScreen(categoryLabel: tr('All Restaurants'), tags: const []),
                ),
              ),
            ),
          ),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.stackSm),
          ),
          const SliverToBoxAdapter(child: _AllRestaurantsList()),
          const SliverToBoxAdapter(
            child: SizedBox(height: TastySpacing.sectionGap),
          ),
          // No Luxe upsell: the subscription it sold ("30 days free, then
          // 32 000 FC / month") has no backend.
          //
          // Room for what floats over the bottom of the list: the tab bar
          // and the order card (HomeShell extends the body behind both and
          // reports their height as the bottom padding), so the last
          // restaurant can always be scrolled clear of them.
          // ShellBottomInset: the larger of what the shell reports and what
          // it really drew (staging QA P11).
          SliverToBoxAdapter(
            child: ShellInsetBuilder(builder: (context, bottom) => SizedBox(height: 32 + bottom)),
          ),
        ],
        ),
      ),
    );
  }
}

class _CinematicHero extends StatelessWidget {
  const _CinematicHero({this.onEtaTap, this.onSearchTap});
  final VoidCallback? onEtaTap;
  final VoidCallback? onSearchTap;
  // TastyLife's own photograph, shipped with the app (audit NF-090). The
  // old one came from a design tool's temporary link that could expire,
  // cost data on 2G and depended on a third party.
  static const _bg = 'assets/restaurants/plateau-mix-shawarma.jpg';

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
          // Lower than it was (plan F10), so the restaurants start sooner.
          aspectRatio: compact ? 16 / 20 : 16 / 10,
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
                child: ListenableSelector<bool>(
                  listenable: AppState.instance,
                  select: () => AppState.instance.session?.activeOrder == null,
                  builder: (context, noOrder, _) => noOrder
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
                    ListenableSelector<String>(
                      listenable: AppState.instance,
                      select: () => AppState.instance.isAuthenticated ? AppState.instance.firstName : '',
                      builder: (context, firstName, _) => Text(
                        // The city's clock, not the phone's (staging QA P11).
                        homeGreeting(CityClock.now(), firstName),
                        style: text.titleLarge?.copyWith(color: Colors.white),
                      ),
                    ),
                    if (!compact && textScaleOf(context) <= 1.15) ...[
                      const SizedBox(height: 6),
                      Text(
                        // Matches the greeting's time of day (staging QA
                        // P11: "Good morning" beside "...tonight").
                        homeTagline(CityClock.now()),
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
                        child: LayoutBuilder(
                          builder: (context, bar) => Row(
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
                                  // Full-strength muted ink: readable on the
                                  // light and the dark pane (TL-028).
                                  style: text.bodyMedium?.copyWith(
                                    color: scheme.onSurfaceVariant,
                                  ),
                                  overflow: TextOverflow.ellipsis,
                                ),
                              ),
                              // The craving search ("Find My Craving"), moved
                              // here from the Discover tab (TastyLife Plus
                              // package): a small button inside the bar. Its
                              // own tap, so it does not open plain search. At
                              // most 55% of the bar: on a narrow phone its
                              // words shorten instead of the bar overflowing.
                              ConstrainedBox(
                                constraints: BoxConstraints(maxWidth: bar.maxWidth * 0.55),
                                child: const _AskForCravingButton(),
                              ),
                            ],
                          ),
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
      // Restaurants with a salads section, not every burger place.
      tags: ['salads'],
    ),
    _PromoItem(
      'Desserts',
      'assets/restaurants/tacos-glaces.jpg',
      false,
      tags: ['desserts'],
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
      // Taller with the label when the type is large, so it is not cut.
      height: 110 + (textScaleOf(context) - 1).clamp(0.0, 1.5) * 16,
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
              onCategoryTap(tr(p.label), p.tags);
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
                Text(tr(p.label), style: text.labelMedium),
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
                // Wraps to a second line rather than run off the edge.
                Wrap(
                  spacing: TastySpacing.stackSm,
                  runSpacing: 4,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  children: [?trailing, seeAll],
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

/// The signed-in customer's points, as the backend counts them
/// (`GET /customer/loyalty`, held on the session): the first banner of the
/// carousel (HungerStation plan F10 moved it there).
///
/// Nothing at all for a guest, or while the balance has not arrived: a tier
/// and a points total shown to somebody without an account is a claim about
/// an account they do not have.
class _PointsBanner extends StatelessWidget {
  const _PointsBanner({required this.balance, required this.onTap});

  final LoyaltyBalance balance;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final state = AppState.instance;
    return Material(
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
            border: Border.all(color: scheme.primary.withValues(alpha: 0.25)),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Row(
                children: [
                  Icon(Icons.workspace_premium, color: scheme.primary, size: 20),
                  const SizedBox(width: 8),
                  Flexible(
                    // The same tier name as Profile and Rewards (TL-039).
                    child: Text(
                      state.memberTier ?? tr('TastyLife member'),
                      style: text.titleSmall,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 4),
              Text(
                tr('{pts} pts', {'pts': balance.points}),
                style: text.titleMedium?.copyWith(color: scheme.primary, fontWeight: FontWeight.w800),
              ),
              const SizedBox(height: 4),
              Text(
                tr('Worth {valueCentimes} off your next order', {
                  'valueCentimes': formatFc(balance.valueCentimes ~/ 100),
                }),
                style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// A promoted restaurant as a banner: its photo (or its logo on the brand
/// colour), its name and its time window. Opens its menu.
class _PromotedBanner extends StatelessWidget {
  const _PromotedBanner({required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final fee = RestaurantFacts.fee(restaurant);
    return Material(
      key: Key('home-promoted-${restaurant.id}'),
      color: Colors.transparent,
      borderRadius: TastyRadii.xlRadius,
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => openRestaurant(context, restaurant),
        child: Stack(
          fit: StackFit.expand,
          children: [
            TastyFoodImage(path: restaurant.heroImage, logoAsset: restaurant.logoAsset, fit: BoxFit.cover),
            const DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [Colors.transparent, Color(0xCC000000)],
                ),
              ),
            ),
            Positioned(
              left: 16,
              right: 16,
              bottom: 12,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                    decoration: BoxDecoration(color: TastyColors.primary, borderRadius: TastyRadii.fullRadius),
                    child: Text(
                      tr('Featured'),
                      style: text.labelSmall?.copyWith(color: TastyColors.onPrimary, fontWeight: FontWeight.w800),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    restaurant.name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: text.titleMedium?.copyWith(color: Colors.white, fontWeight: FontWeight.w800),
                  ),
                  Text(
                    [restaurant.etaRange, ?fee].join(' · '),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: text.labelMedium?.copyWith(color: Colors.white.withValues(alpha: 0.9)),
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

/// One carousel under search (HungerStation plan F9): the points balance and
/// the promoted restaurants. Moves on every 4 seconds, stops for good once
/// touched, and never moves on its own when the phone asks for less motion.
/// Nothing at all when there is nothing to show.
class _PromoCarousel extends StatefulWidget {
  const _PromoCarousel({required this.onPointsTap});

  final VoidCallback onPointsTap;

  @override
  State<_PromoCarousel> createState() => _PromoCarouselState();
}

class _PromoCarouselState extends State<_PromoCarousel> {
  final PageController _pages = PageController();
  Timer? _auto;
  bool _touched = false;
  int _page = 0;
  int _count = 0;

  @override
  void initState() {
    super.initState();
    _auto = Timer.periodic(const Duration(seconds: 4), (_) => _advance());
  }

  void _advance() {
    if (!mounted || _touched || _count < 2 || !_pages.hasClients) return;
    if (MediaQuery.disableAnimationsOf(context)) return;
    _pages.animateToPage((_page + 1) % _count, duration: TastyMotion.durationMd, curve: TastyMotion.standard);
  }

  void _stop() {
    if (_touched) return;
    _touched = true;
    _auto?.cancel();
  }

  @override
  void dispose() {
    _auto?.cancel();
    _pages.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final catalogue = CustomerServices.instance.catalogue;
    return ListenableBuilder(
      listenable: Listenable.merge([AppState.instance, catalogue]),
      builder: (context, _) {
        final state = AppState.instance;
        final balance = state.isAuthenticated ? state.session?.loyaltyBalance : null;
        final promoted = catalogue.restaurants.where((r) => r.promoted).take(4).toList();
        final banners = <Widget>[
          if (balance != null) _PointsBanner(balance: balance, onTap: widget.onPointsTap),
          for (final r in promoted) _PromotedBanner(restaurant: r),
        ];
        _count = banners.length;
        if (_page >= _count) _page = 0;

        if (banners.isEmpty) {
          // The first answer is on its way: hold the banner's place (F8).
          if (catalogue.status == DiscoveryStatus.loading) {
            return const Padding(
              padding: EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackLg, TastySpacing.marginPage, 0),
              child: PlaceholderList(kind: PlaceholderKind.rail, count: 1),
            );
          }
          return const SizedBox.shrink();
        }

        final scheme = Theme.of(context).colorScheme;
        final height = 140 + (textScaleOf(context).clamp(1.0, 2.0) - 1.0) * 90;
        return Padding(
          padding: const EdgeInsets.only(top: TastySpacing.stackLg),
          child: Column(
            key: const Key('home-carousel'),
            mainAxisSize: MainAxisSize.min,
            children: [
              SizedBox(
                height: height,
                child: Listener(
                  onPointerDown: (_) => _stop(),
                  child: PageView.builder(
                    controller: _pages,
                    itemCount: banners.length,
                    onPageChanged: (i) => setState(() => _page = i),
                    itemBuilder: (_, i) => Padding(
                      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                      child: banners[i],
                    ),
                  ),
                ),
              ),
              if (banners.length > 1) ...[
                const SizedBox(height: TastySpacing.stackSm),
                ExcludeSemantics(
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      for (var i = 0; i < banners.length; i++)
                        AnimatedContainer(
                          duration: TastyMotion.durationSm,
                          margin: const EdgeInsets.symmetric(horizontal: 3),
                          width: i == _page ? 18 : 6,
                          height: 6,
                          decoration: BoxDecoration(
                            color: i == _page ? scheme.primary : scheme.outlineVariant,
                            borderRadius: TastyRadii.fullRadius,
                          ),
                        ),
                    ],
                  ),
                ),
              ],
            ],
          ),
        );
      },
    );
  }
}

/// Changes only when the favourites do, not with every dish in the bag.
final Listenable _favourites = _FavouriteIds();

class _FavouriteIds extends ChangeNotifier {
  _FavouriteIds() {
    CartController.instance.addListener(_onCart);
  }

  String _last = CartController.instance.favoriteIds.join(',');

  void _onCart() {
    final next = CartController.instance.favoriteIds.join(',');
    if (next == _last) return;
    _last = next;
    notifyListeners();
  }
}

/// Every restaurant that delivers here, with the sort and filter chips
/// above (plan F5) and the closed ones at the bottom under "Closed now"
/// (plan F6). Each row opens the real [RestaurantDetailScreen].
class _AllRestaurantsList extends StatefulWidget {
  const _AllRestaurantsList();

  @override
  State<_AllRestaurantsList> createState() => _AllRestaurantsListState();
}

class _AllRestaurantsListState extends State<_AllRestaurantsList> {
  Set<RestaurantFilter> _active = const {};

  @override
  Widget build(BuildContext context) {
    final catalogue = CustomerServices.instance.catalogue;

    return ListenableBuilder(
      // The layout preference is local, the restaurants are the backend's
      // answer for wherever the customer currently is, and the favourites
      // go first.
      listenable: Listenable.merge([AppState.instance, catalogue, _favourites]),
      builder: (context, _) {
        final asCards = AppState.instance.restaurantLayout == RestaurantListLayout.card;

        // No place yet, the first answer on its way (grey rows, F8), nobody
        // delivers there, or the server could not be reached.
        final state = CatalogueStateView(catalogue: catalogue);
        if (state.isNotShowingList) {
          return Padding(
            padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
            child: state.build(context),
          );
        }

        final all = catalogue.restaurants;
        final shown = RestaurantFilters.apply(all, _active);
        // The customer's favourites first (personal Home).
        final open = favouritesFirst(
          shown.where((r) => r.canOrder).toList(),
          CartController.instance.favoriteIds,
        );
        final closed = shown.where((r) => !r.canOrder).toList();

        Widget entry(Restaurant r) => Padding(
              padding: const EdgeInsets.only(bottom: TastySpacing.gutterCard),
              child: asCards ? RestaurantCard(restaurant: r) : RestaurantRow(restaurant: r),
            );

        return Column(
          key: const Key('home-all-restaurants'),
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            FilterChips(
              offered: RestaurantFilters.offered(all),
              active: _active,
              resultCount: shown.length,
              onChanged: (next) => setState(() => _active = next),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (shown.isEmpty) FilterNoMatch(onClear: () => setState(() => _active = const {})),
                  for (final r in open) entry(r),
                  if (closed.isNotEmpty) ...[
                    Padding(
                      padding: const EdgeInsets.only(top: TastySpacing.stackSm, bottom: TastySpacing.stackMd),
                      child: Text(
                        tr('Closed now'),
                        key: const Key('home-closed-header'),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                    ),
                    for (final r in closed) entry(r),
                  ],
                ],
              ),
            ),
          ],
        );
      },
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
        // The glass follows the theme (TL-028): a light pane in dark mode
        // held light grey text on near-white, which could not be read.
        child: Container(
          padding: padding,
          decoration: BoxDecoration(
            color: Theme.of(context).brightness == Brightness.dark
                ? Theme.of(context).colorScheme.surfaceContainerHigh.withValues(alpha: 0.85)
                : Colors.white.withValues(alpha: 0.7),
            borderRadius: borderRadius,
            border: Border.all(color: Colors.white.withValues(alpha: 0.25)),
          ),
          child: child,
        ),
      ),
    );
  }
}

/// A picture that failed to load, in the theme's own quiet colours (TL-028):
/// the fixed light grey glared in dark mode.
Widget _imageFallback(BuildContext context, Object _, StackTrace? _) {
  final scheme = Theme.of(context).colorScheme;
  return Container(
    color: scheme.surfaceContainerHigh,
    child: Icon(Icons.broken_image_outlined, color: scheme.onSurfaceVariant),
  );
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
  final name = capitaliseName(firstName);
  return name.isEmpty
      ? greeting
      : tr('{greeting}, {name}', {'greeting': greeting, 'name': name});
}

/// The line under the greeting, for the same time of day as [homeGreeting].
@visibleForTesting
String homeTagline(DateTime now) => now.hour < 5 || now.hour >= 18
    ? tr('Discover the finest culinary experiences in Kinshasa tonight.')
    : now.hour < 12
    ? tr('Discover the finest culinary experiences in Kinshasa this morning.')
    : tr('Discover the finest culinary experiences in Kinshasa this afternoon.');

/// A name as people write it (TL-057): "jérôme" is greeted as "Jérôme",
/// "jean-paul" as "Jean-Paul". Only first letters are raised; the rest is
/// left as the customer typed it ("McKenzie" stays "McKenzie").
@visibleForTesting
String capitaliseName(String name) {
  final buffer = StringBuffer();
  var startOfWord = true;
  for (final char in name.trim().characters) {
    buffer.write(startOfWord ? char.toUpperCase() : char);
    startOfWord = char == ' ' || char == '-' || char == '\'' || char == '’';
  }
  return buffer.toString();
}

/// "Ask for a craving": opens the craving search from Home's search bar.
/// The words go at large text sizes, leaving the icon, so the bar never
/// overflows on a small phone.
class _AskForCravingButton extends StatelessWidget {
  const _AskForCravingButton();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final withWords = textScaleOf(context) <= 1.3;

    return Semantics(
      button: true,
      label: tr('Ask for a craving'),
      child: Material(
        key: const Key('home-ask-craving'),
        color: scheme.primaryContainer,
        borderRadius: TastyRadii.fullRadius,
        child: InkWell(
          borderRadius: TastyRadii.fullRadius,
          onTap: () {
            HapticFeedback.selectionClick();
            Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const FindMyCravingScreen()));
          },
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 36, minWidth: 36),
            child: Padding(
              padding: EdgeInsets.symmetric(horizontal: withWords ? 10 : 8),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(Icons.auto_awesome, color: scheme.onPrimaryContainer, size: 18),
                  if (withWords) ...[
                    const SizedBox(width: 6),
                    Flexible(
                      child: ExcludeSemantics(
                        child: Text(
                          tr('Ask for a craving'),
                          maxLines: 1,
                          softWrap: false,
                          overflow: TextOverflow.ellipsis,
                          style: text.labelMedium?.copyWith(color: scheme.onPrimaryContainer, fontWeight: FontWeight.w700),
                        ),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}
