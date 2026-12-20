import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/ad_models.dart';
import '../../l10n/tr.dart';
import '../../widgets/sheet_header.dart';
import '../../models/restaurant.dart';
import '../../screens/customer/category_restaurants_screen.dart';
import '../../screens/customer/explore_categories_screen.dart';
import '../../screens/customer/help_support_screen.dart';
import '../../screens/customer/restaurant_detail_screen.dart';
import '../../screens/customer/smart_search_screen.dart';
import '../../widgets/restaurant_cover.dart';
import '../../widgets/tasty_food_image.dart';
import '../../widgets/tasty_density.dart';
import '../favourites/favourites_screen.dart';
import '../orders/order_history_screen.dart';
import '../rewards/rewards_screen.dart';
import '../session/customer_services.dart';
import 'ads_controller.dart';

/// Promoted banners on Home (owner request, like HungerStation): the
/// carousel at the top and the "Picked for you" row. Each carries an "Ad"
/// label and opens its target when tapped; views and taps are counted
/// (AdsController). Nothing is drawn when there are no banners.

/// The small "Ad" label every promoted banner carries.
class AdLabel extends StatelessWidget {
  const AdLabel({super.key});

  @override
  Widget build(BuildContext context) {
    return Container(
      key: const Key('ad-label'),
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: Colors.black.withValues(alpha: 0.62),
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(
        tr('Ad'),
        style: Theme.of(context).textTheme.labelSmall?.copyWith(color: Colors.white, fontWeight: FontWeight.w700),
      ),
    );
  }
}

/// The carousel at the top of Home. Turns by itself every few seconds,
/// stops while a finger is on it, and does not turn at all when the phone
/// asks for less motion.
class HomeAdCarousel extends StatefulWidget {
  const HomeAdCarousel({super.key, this.turnEvery = const Duration(seconds: 5)});

  final Duration turnEvery;

  @override
  State<HomeAdCarousel> createState() => _HomeAdCarouselState();
}

class _HomeAdCarouselState extends State<HomeAdCarousel> {
  final PageController _pages = PageController(viewportFraction: 0.92);
  Timer? _timer;
  bool _touching = false;
  int _page = 0;

  AdsController? get _ads => CustomerServices.instance.ads;

  @override
  void dispose() {
    _timer?.cancel();
    _pages.dispose();
    super.dispose();
  }

  /// Turning on only with two banners or more, and never with reduced motion.
  void _syncTimer(int count) {
    final wanted = count > 1 && !MediaQuery.of(context).disableAnimations;
    if (!wanted) {
      _timer?.cancel();
      _timer = null;
    } else {
      _timer ??= Timer.periodic(widget.turnEvery, (_) => _turn());
    }
  }

  void _turn() {
    final count = _ads?.banners.carousel.length ?? 0;
    if (!mounted || _touching || !_pages.hasClients || count < 2) return;
    final next = (_page + 1) % count;
    if (next == 0) {
      _pages.jumpToPage(0);
    } else {
      _pages.nextPage(duration: const Duration(milliseconds: 450), curve: Curves.easeOutCubic);
    }
  }

  @override
  Widget build(BuildContext context) {
    final ads = _ads;
    if (ads == null) return const SizedBox.shrink();

    return ListenableBuilder(
      listenable: ads,
      builder: (context, _) {
        final banners = ads.banners.carousel;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (!mounted) return;
          _syncTimer(banners.length);
          if (banners.isNotEmpty) ads.seen(banners[_page < banners.length ? _page : 0]);
        });
        if (banners.isEmpty) return const SizedBox.shrink();
        if (_page >= banners.length) _page = 0;

        return Padding(
          padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
          child: Column(
            key: const Key('home-ad-carousel'),
            children: [
              // Stops turning while touched: someone reading or swiping should
              // not have the banner moved from under their finger.
              Listener(
                onPointerDown: (_) => _touching = true,
                onPointerUp: (_) => _touching = false,
                onPointerCancel: (_) => _touching = false,
                child: AspectRatio(
                  aspectRatio: 2.1,
                  child: PageView.builder(
                    controller: _pages,
                    itemCount: banners.length,
                    onPageChanged: (i) {
                      setState(() => _page = i);
                      ads.seen(banners[i]);
                    },
                    itemBuilder: (context, i) => Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 4),
                      child: _CarouselBanner(banner: banners[i], onTap: () => openAd(context, banners[i])),
                    ),
                  ),
                ),
              ),
              if (banners.length > 1) ...[
                const SizedBox(height: 8),
                ExcludeSemantics(
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      for (var i = 0; i < banners.length; i++)
                        AnimatedContainer(
                          duration: const Duration(milliseconds: 200),
                          margin: const EdgeInsets.symmetric(horizontal: 3),
                          width: i == _page ? 18 : 6,
                          height: 6,
                          decoration: BoxDecoration(
                            color: i == _page ? TastyColors.primary : Colors.black26,
                            borderRadius: BorderRadius.circular(3),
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

class _CarouselBanner extends StatelessWidget {
  const _CarouselBanner({required this.banner, required this.onTap});

  final PromotedBanner banner;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final width = MediaQuery.sizeOf(context).width * MediaQuery.devicePixelRatioOf(context);
    final url = banner.imageFor(width);

    return Semantics(
      button: true,
      label: tr('Ad: {title}', {'title': banner.title}),
      excludeSemantics: true,
      child: Material(
        borderRadius: TastyRadii.cardRadius,
        clipBehavior: Clip.antiAlias,
        color: Theme.of(context).colorScheme.surfaceContainer,
        child: InkWell(
          key: Key('ad-banner-${banner.id}'),
          onTap: onTap,
          child: Stack(
            fit: StackFit.expand,
            children: [
              if (url != null)
                Image.network(
                  url,
                  fit: BoxFit.cover,
                  excludeFromSemantics: true,
                  errorBuilder: (context, _, _) => const SizedBox.shrink(),
                ),
              const PositionedDirectional(top: 10, start: 10, child: AdLabel()),
            ],
          ),
        ),
      ),
    );
  }
}

/// "Picked for you": promoted restaurants, as cards with the "Ad" label.
class PickedForYouRow extends StatelessWidget {
  const PickedForYouRow({super.key, this.header});

  /// The section title, drawn only when there is something to show.
  final Widget? header;

  @override
  Widget build(BuildContext context) {
    final ads = CustomerServices.instance.ads;
    if (ads == null) return const SizedBox.shrink();

    return ListenableBuilder(
      listenable: Listenable.merge([ads, CustomerServices.instance.catalogue]),
      builder: (context, _) {
        final banners = ads.banners.pickedForYou.where((b) => restaurantForAd(b) != null).toList(growable: false);
        if (banners.isEmpty) return const SizedBox.shrink();
        final scale = textScaleOf(context).clamp(1.0, 2.0);

        return Column(
          key: const Key('home-picked-for-you'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            ?header,
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              height: 196 + (scale - 1.0) * 80,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                itemCount: banners.length,
                separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.gutterCard),
                itemBuilder: (context, i) {
                  final banner = banners[i];
                  // Built as it scrolls into view: that is when it was seen.
                  WidgetsBinding.instance.addPostFrameCallback((_) => ads.seen(banner));
                  return SizedBox(
                    width: 240,
                    child: _PickedCard(banner: banner, onTap: () => openAd(context, banner)),
                  );
                },
              ),
            ),
            const SizedBox(height: TastySpacing.sectionGap),
          ],
        );
      },
    );
  }
}

class _PickedCard extends StatelessWidget {
  const _PickedCard({required this.banner, required this.onTap});

  final PromotedBanner banner;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final restaurant = restaurantForAd(banner)!;
    final picture = banner.imageFor(600);

    return Semantics(
      button: true,
      label: tr('Ad: {title}', {'title': banner.title}),
      excludeSemantics: true,
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: Key('ad-banner-${banner.id}'),
          onTap: onTap,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    if (picture != null)
                      Image.network(
                        picture,
                        fit: BoxFit.cover,
                        excludeFromSemantics: true,
                        errorBuilder: (context, _, _) => RestaurantCover(restaurant: restaurant, logoSize: 36),
                      )
                    else
                      RestaurantCover(restaurant: restaurant, logoSize: 36),
                    const PositionedDirectional(top: 8, start: 8, child: AdLabel()),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(TastySpacing.stackSm),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(restaurant.name, style: text.titleSmall, maxLines: 1, overflow: TextOverflow.ellipsis),
                    if (restaurant.cuisine.isNotEmpty)
                      Text(
                        restaurant.cuisine,
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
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

/// The storefront a banner points at: the catalogue's own (with its state
/// and menu) when it is in the list, otherwise one built from the banner.
/// Null for a banner that does not point at a restaurant.
Restaurant? restaurantForAd(PromotedBanner banner) {
  final branchId = banner.target.branchId ?? banner.restaurant?.branchId;
  if (branchId != null && branchId.isNotEmpty) {
    final listed = CustomerServices.instance.catalogue.byBranchId(branchId);
    if (listed != null) return listed;
  }
  final ad = banner.restaurant;
  if (ad == null || ad.branchId.isEmpty) return null;
  return Restaurant(
    id: ad.id,
    branchId: ad.branchId,
    name: ad.name,
    cuisine: ad.cuisines.map((c) => c.name).join(', '),
    cuisineCodes: [for (final c in ad.cuisines) c.code.toLowerCase()],
    district: '',
    heroImage: ad.coverUrl ?? '',
    coverUrl: ad.coverUrl,
    coverSizes: ad.coverSizes,
    logoUrl: ad.logoUrl,
    orderable: ad.orderable,
    rating: 0,
    reviewCount: 0,
    etaMinutes: 0,
    deliveryFee: 0,
    priceLevel: '',
    menu: const [],
  );
}

/// Open what a banner points at, and count the tap.
void openAd(BuildContext context, PromotedBanner banner) {
  HapticFeedback.selectionClick();
  CustomerServices.instance.ads?.tapped(banner);

  final navigator = Navigator.of(context);
  void push(Widget screen) => navigator.push(MaterialPageRoute(builder: (_) => screen));
  final target = banner.target;

  switch (target.type) {
    case AdTargetType.restaurant:
    case AdTargetType.dish:
      {
        final restaurant = restaurantForAd(banner);
        if (restaurant == null) {
          _say(context, tr('This offer is not available where you are.'));
          return;
        }
        push(RestaurantDetailScreen(
          restaurant: restaurant,
          openItemId: target.type == AdTargetType.dish ? target.itemId : null,
        ));
      }
    case AdTargetType.cuisine:
      {
        final code = target.cuisineCode;
        if (code == null || code.isEmpty) return;
        push(CategoryRestaurantsScreen(categoryLabel: target.cuisineName ?? code, tags: [code]));
      }
    case AdTargetType.promoCode:
      {
        final code = target.promoCode;
        if (code == null || code.isEmpty) return;
        _showPromoCode(context, code, banner.title);
      }
    case AdTargetType.appLink:
      {
        final Widget? screen = switch (target.appPath) {
          '/rewards' => const CustomerRewardsScreen(),
          '/orders' => const CustomerOrderHistoryScreen(),
          '/favourites' => const FavouritesScreen(),
          '/search' => const SmartSearchScreen(),
          '/explore' => const ExploreCategoriesScreen(),
          '/help' => const HelpSupportScreen(),
          _ => null,
        };
        if (screen != null) push(screen);
      }
    case AdTargetType.unknown:
      return;
  }
}

void _say(BuildContext context, String message) {
  ScaffoldMessenger.maybeOf(context)?.showSnackBar(
    SnackBar(content: Text(message), behavior: SnackBarBehavior.floating),
  );
}

/// A promo-code banner: the code, to copy and use at checkout.
void _showPromoCode(BuildContext context, String code, String title) {
  showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    builder: (sheet) {
      final text = Theme.of(sheet).textTheme;
      return SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.marginPage),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              SheetHeader(title: title),
              const SizedBox(height: TastySpacing.stackMd),
              Text(tr('Promo code'), style: text.labelMedium),
              SelectableText(code, key: const Key('ad-promo-code'), style: text.headlineSmall?.copyWith(fontWeight: FontWeight.w700)),
              const SizedBox(height: 4),
              Text(tr('Type this code at checkout to use it.'), style: text.bodySmall),
              const SizedBox(height: TastySpacing.stackMd),
              SizedBox(
                width: double.infinity,
                child: FilledButton.icon(
                  icon: const Icon(Icons.copy_rounded),
                  label: Text(tr('Copy code')),
                  onPressed: () {
                    Clipboard.setData(ClipboardData(text: code));
                    Navigator.of(sheet).pop();
                    _say(context, tr('Code copied.'));
                  },
                ),
              ),
            ],
          ),
        ),
      );
    },
  );
}


/// The one promoted card on the order tracking screen while the order is on
/// its way (design benchmark, Dec 2026): its picture or the restaurant's
/// cover, its title, marked "Ad"; a tap opens it like any banner. Nothing
/// when the console has none for this place.
class TrackingAdCard extends StatelessWidget {
  const TrackingAdCard({super.key});

  @override
  Widget build(BuildContext context) {
    final ads = CustomerServices.instance.ads;
    if (ads == null) return const SizedBox.shrink();
    return ListenableBuilder(
      listenable: ads,
      builder: (context, _) {
        final list = ads.banners.orderTracking;
        if (list.isEmpty) return const SizedBox.shrink();
        final banner = list.first;
        WidgetsBinding.instance.addPostFrameCallback((_) => ads.seen(banner));
        final scheme = Theme.of(context).colorScheme;
        final text = Theme.of(context).textTheme;
        final picture = banner.imageFor(160) ?? banner.restaurant?.coverUrl;
        final subtitle = banner.target.itemName ?? banner.restaurant?.name ?? banner.target.cuisineName;
        return Semantics(
          button: true,
          label: tr('Ad: {title}', {'title': banner.title}),
          excludeSemantics: true,
          child: Material(
            key: const Key('tracking-ad'),
            color: scheme.surfaceContainerLowest,
            shape: RoundedRectangleBorder(
              borderRadius: TastyRadii.cardRadius,
              side: BorderSide(color: scheme.outlineVariant),
            ),
            child: InkWell(
              borderRadius: TastyRadii.cardRadius,
              onTap: () => openAd(context, banner),
              child: Padding(
                padding: const EdgeInsets.all(10),
                child: Row(
                  children: [
                    ClipRRect(
                      borderRadius: TastyRadii.mdRadius,
                      child: SizedBox(
                        width: 56,
                        height: 56,
                        child: TastyFoodImage(path: picture ?? '', fit: BoxFit.cover),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(banner.title, maxLines: 2, overflow: TextOverflow.ellipsis, style: text.titleSmall),
                          if (subtitle != null && subtitle != banner.title)
                            Text(subtitle, maxLines: 1, overflow: TextOverflow.ellipsis, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    const AdLabel(),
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
