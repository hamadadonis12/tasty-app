import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/browse_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/browse/quick_add.dart';
import '../../features/orders/order_history_screen.dart';
import '../../features/orders/reorder.dart';
import '../../features/session/customer_services.dart';
import '../../features/session/customer_session.dart';
import '../../l10n/tr.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../widgets/restaurant_facts.dart';
import '../../widgets/offer_label.dart';
import '../../widgets/restaurant_cover.dart';
import '../../widgets/restaurant_row.dart' show FavouriteHeart, RestaurantFactsLine, openRestaurant;
import '../../widgets/placeholder_list.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../../widgets/tasty_density.dart';
import 'offers_screen.dart';
import 'restaurant_detail_screen.dart';
import 'smart_search_screen.dart';

/// The personal parts of Home (customer app "Browse & menu", plan F7, F10):
/// recent searches, "Your usual", the Offers row and "Order again". Each is
/// its own widget, added to Home's list with one line, and each hides itself
/// when it has nothing true to show - no invented habits, no empty rails.

/// Pull to refresh on Home: the restaurants and their menus, the Offers
/// list and "Your usual", all at once, keeping what is on screen meanwhile.
Future<void> refreshHome() async {
  final services = CustomerServices.instance;
  await Future.wait<void>([
    services.catalogue.refreshAll(),
    services.browse.refreshOffers(),
    services.browse.refreshUsual(force: true),
  ]);
}

/// A heading with an optional "See all".
class HomeSectionHeader extends StatelessWidget {
  const HomeSectionHeader({super.key, required this.title, this.onSeeAll, this.subtitle});

  final String title;
  final String? subtitle;
  final VoidCallback? onSeeAll;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: text.titleMedium),
                if (subtitle != null)
                  Text(subtitle!, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
              ],
            ),
          ),
          if (onSeeAll != null)
            TextButton(
              onPressed: onSeeAll,
              style: TextButton.styleFrom(minimumSize: const Size(44, 44)),
              child: Text(tr('See All'), style: text.labelMedium?.copyWith(color: scheme.onSurface)),
            ),
        ],
      ),
    );
  }
}

/// Rails grow with the customer's text size, like Home's other rails.
double _railHeight(BuildContext context, double base) => base + (textScaleOf(context).clamp(1.0, 2.0) - 1.0) * 90;

/// The section with room after it, or nothing at all.
Widget _section({required List<Widget> children}) => Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.sectionGap),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children),
    );

/// A personal section that arrives after the page (it is read from the
/// server once Home is open) grows into place instead of pushing everything
/// below it down in one jump (plan F8).
class _GrowIn extends StatelessWidget {
  const _GrowIn({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => AnimatedSize(
        duration: TastyMotion.durationMd,
        curve: TastyMotion.standard,
        alignment: Alignment.topCenter,
        child: child,
      );
}

/// [restaurants] with the customer's favourites first (personal Home), in
/// the order they were in otherwise. A favourite that cannot take an order
/// now stays where it was: a closed restaurant above open ones is a tap
/// that leads nowhere.
List<Restaurant> favouritesFirst(List<Restaurant> restaurants, Iterable<String> favouriteIds) {
  final favourites = favouriteIds.toSet();
  if (favourites.isEmpty) return restaurants;
  bool first(Restaurant r) => r.canOrder && favourites.contains(r.id);
  return [
    ...restaurants.where(first),
    ...restaurants.where((r) => !first(r)),
  ];
}

// --- Recent searches ---------------------------------------------------------

/// What this customer searched for lately on this phone, one tap from the
/// results. Hidden until there is something.
class HomeRecentSearches extends StatelessWidget {
  const HomeRecentSearches({super.key});

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: CartController.instance,
      builder: (context, _) {
        final recents = CartController.instance.recentSearches;
        if (recents.isEmpty) return const SizedBox.shrink();
        return Padding(
          key: const Key('home-recent-searches'),
          padding: const EdgeInsets.only(bottom: TastySpacing.stackLg),
          child: SizedBox(
            height: 48,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
              itemCount: recents.length,
              separatorBuilder: (_, _) => const SizedBox(width: 8),
              itemBuilder: (context, i) => Center(
                child: ActionChip(
                  key: Key('home-recent-${recents[i]}'),
                  avatar: const Icon(Icons.history, size: 16),
                  label: Text(recents[i]),
                  onPressed: () {
                    HapticFeedback.selectionClick();
                    Navigator.of(context).push(
                      MaterialPageRoute(builder: (_) => SmartSearchScreen(initialQuery: recents[i])),
                    );
                  },
                ),
              ),
            ),
          ),
        );
      },
    );
  }
}

// --- Your usual --------------------------------------------------------------

/// "Your usual": the dishes this customer has had delivered again and
/// again, each one tap from the bag with the same options. Signed in only,
/// and only once there is a habit (two orders or more).
class HomeYourUsual extends StatefulWidget {
  const HomeYourUsual({super.key});

  @override
  State<HomeYourUsual> createState() => _HomeYourUsualState();
}

class _HomeYourUsualState extends State<HomeYourUsual> {
  @override
  void initState() {
    super.initState();
    CustomerServices.instance.browse.refreshUsual();
    CustomerServices.instance.session.addListener(_onSession);
  }

  @override
  void dispose() {
    CustomerServices.instance.session.removeListener(_onSession);
    super.dispose();
  }

  /// Signed in, or an order arrived: read it again (no more often than the
  /// controller allows).
  void _onSession() {
    if (CustomerServices.instance.session.isAuthenticated) CustomerServices.instance.browse.refreshUsual();
  }

  @override
  Widget build(BuildContext context) {
    final browse = CustomerServices.instance.browse;
    return _GrowIn(
      child: ListenableBuilder(
      listenable: Listenable.merge([browse, CustomerServices.instance.session]),
      builder: (context, _) {
        if (!CustomerServices.instance.session.isAuthenticated) return const SizedBox.shrink();
        final dishes = browse.usual;
        if (dishes.isEmpty) return const SizedBox.shrink();
        final height = _railHeight(context, 188);
        return _section(
          children: [
            HomeSectionHeader(title: tr('Your usual'), subtitle: tr('One tap puts it back in your bag')),
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              key: const Key('home-your-usual'),
              height: height,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                itemCount: dishes.length,
                separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.stackMd),
                itemBuilder: (context, i) => SizedBox(width: 240, child: _UsualCard(dish: dishes[i])),
              ),
            ),
          ],
        );
      },
      ),
    );
  }
}

class _UsualCard extends StatelessWidget {
  const _UsualCard({required this.dish});

  final UsualDish dish;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final restaurant = CustomerServices.instance.catalogue.byBranchId(dish.branchId);
    final reachable = restaurant != null;

    return Material(
      key: Key('usual-${dish.itemId}'),
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () => addUsualDish(context, dish),
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  RestaurantLogoBadge(
                    restaurantId: restaurant?.assetKey ?? restaurant?.id ?? dish.restaurantId ?? dish.branchId,
                    restaurantName: dish.restaurant ?? '',
                    size: 32,
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      dish.restaurant ?? '',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              Text(dish.name, maxLines: 2, overflow: TextOverflow.ellipsis, style: text.titleSmall),
              if (dish.modifierNames.isNotEmpty)
                Text(
                  dish.modifierNames.join(', '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              const Spacer(),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      reachable
                          ? tr('Ordered {count} times', {'count': dish.timesOrdered})
                          : tr('Not delivering to you right now'),
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
                  Semantics(
                    button: true,
                    label: tr('Add {dish} to your bag', {'dish': dish.name}),
                    excludeSemantics: true,
                    child: Material(
                      key: Key('usual-add-${dish.itemId}'),
                      color: reachable ? scheme.primary : scheme.surfaceContainerHigh,
                      shape: const CircleBorder(),
                      child: InkWell(
                        customBorder: const CircleBorder(),
                        onTap: () => addUsualDish(context, dish),
                        child: SizedBox(
                          width: 44,
                          height: 44,
                          child: Icon(Icons.add, color: reachable ? scheme.onPrimary : scheme.onSurfaceVariant),
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

// --- Offers ------------------------------------------------------------------

/// The Offers row: restaurants near the customer with a deal on, best first,
/// and "See all" for the Offers screen. Built from the restaurant list on
/// screen, so it appears with it.
class HomeOffersRow extends StatelessWidget {
  const HomeOffersRow({super.key});

  @override
  Widget build(BuildContext context) {
    final services = CustomerServices.instance;
    return ListenableBuilder(
      listenable: Listenable.merge([services.browse, services.catalogue]),
      builder: (context, _) {
        final loading = services.catalogue.status == DiscoveryStatus.loading;
        final deals = services.browse.offers.take(10).toList();
        // Taller than the other rails as the text grows: the name and the
        // facts line both wrap in a card 230 wide (320 px at 200%).
        final height = 160 + (textScaleOf(context).clamp(1.0, 2.0) - 1.0) * 250;
        if (deals.isEmpty) {
          // Grey cards hold the row's place while the first list loads.
          if (!loading) return const SizedBox.shrink();
          return _section(
            children: [
              PlaceholderShimmer(
                child: SizedBox(
                  height: height,
                  child: ListView.separated(
                    scrollDirection: Axis.horizontal,
                    physics: const NeverScrollableScrollPhysics(),
                    padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                    itemCount: 3,
                    separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.gutterCard),
                    itemBuilder: (_, _) => PlaceholderBox(width: 230, height: height, radius: TastyRadii.card),
                  ),
                ),
              ),
            ],
          );
        }
        return _section(
          children: [
            HomeSectionHeader(
              title: tr('Offers'),
              onSeeAll: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const OffersScreen())),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              key: const Key('home-offers'),
              height: height,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                itemCount: deals.length,
                separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.stackMd),
                itemBuilder: (context, i) => SizedBox(width: 230, child: _DealCard(restaurant: deals[i])),
              ),
            ),
          ],
        );
      },
    );
  }
}

class _DealCard extends StatelessWidget {
  const _DealCard({required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final r = restaurant;
    final offer = r.offers.isEmpty ? null : r.offers.first;
    final label = offer != null
        ? offerLabel(offer)
        : r.freeDelivery
            ? tr('Free delivery')
            : tr('Featured');

    return Material(
      key: Key('home-deal-${r.id}'),
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () {
          HapticFeedback.lightImpact();
          Navigator.of(context).push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: r)));
        },
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              DealPill(
                label: label,
                icon: offer != null
                    ? Icons.local_offer_outlined
                    : r.freeDelivery
                        ? Icons.pedal_bike
                        : Icons.auto_awesome_outlined,
              ),
              const SizedBox(height: 10),
              Row(
                children: [
                  RestaurantLogoBadge(restaurantId: r.assetKey ?? r.id, restaurantName: r.name, size: 40),
                  const SizedBox(width: 10),
                  Expanded(
                    // With the branch (staging QA P11): two "Burger Lab"
                    // cards could not be told apart.
                    child: Text(r.nameWithBranch, maxLines: 2, overflow: TextOverflow.ellipsis, style: text.titleSmall),
                  ),
                ],
              ),
              const Spacer(),
              RestaurantFactsLine(restaurant: r, style: Theme.of(context).textTheme.labelSmall),
            ],
          ),
        ),
      ),
    );
  }
}

// --- Order again -------------------------------------------------------------

/// "Order again" (plan F7): up to ten past delivered orders, newest first,
/// one per restaurant. A tap puts the same dishes back in the bag. Hidden
/// for a guest and for a customer with nothing delivered yet.
class HomeOrderAgain extends StatelessWidget {
  const HomeOrderAgain({super.key});

  /// Delivered orders, newest first, one per restaurant, at most ten.
  static List<CustomerOrder> pick(List<CustomerOrder> past) {
    final seen = <String>{};
    final picked = <CustomerOrder>[];
    for (final order in past) {
      if (order.status != 'delivered') continue;
      final key = order.branchId ?? order.restaurant ?? order.id;
      if (!seen.add(key)) continue;
      picked.add(order);
      if (picked.length == 10) break;
    }
    return picked;
  }

  @override
  Widget build(BuildContext context) {
    final services = CustomerServices.instance;
    return _GrowIn(
      child: ListenableBuilder(
      listenable: Listenable.merge([services.session, services.orders]),
      builder: (context, _) {
        if (!services.session.isAuthenticated) return const SizedBox.shrink();
        final orders = pick(services.orders.past);
        if (orders.isEmpty) return const SizedBox.shrink();
        final height = _railHeight(context, 176);
        return _section(
          children: [
            // "See All": every order, not the cuisine list (TL-053).
            HomeSectionHeader(
              title: tr('Order again'),
              onSeeAll: () => Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const CustomerOrderHistoryScreen()),
              ),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              key: const Key('home-order-again'),
              height: height,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                itemCount: orders.length,
                separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.stackMd),
                itemBuilder: (context, i) => SizedBox(width: 240, child: _OrderAgainCard(order: orders[i])),
              ),
            ),
          ],
        );
      },
      ),
    );
  }
}

class _OrderAgainCard extends StatelessWidget {
  const _OrderAgainCard({required this.order});

  final CustomerOrder order;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final branchId = order.branchId;
    final restaurant = branchId == null ? null : CustomerServices.instance.catalogue.byBranchId(branchId);
    final name = order.restaurant ?? restaurant?.name ?? order.reference;
    final placed = order.placedAt?.toLocal();

    return Material(
      key: Key('order-again-${order.id}'),
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () {
          HapticFeedback.mediumImpact();
          reorderOrder(context, order);
        },
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  RestaurantLogoBadge(
                    restaurantId: restaurant?.assetKey ?? restaurant?.id ?? branchId ?? order.id,
                    restaurantName: name,
                    size: 40,
                  ),
                  const SizedBox(width: 10),
                  Expanded(child: Text(name, maxLines: 2, overflow: TextOverflow.ellipsis, style: text.titleSmall)),
                ],
              ),
              const SizedBox(height: 8),
              Text(
                order.firstItem == null
                    ? tr('{count} items', {'count': order.itemCount})
                    : order.itemCount > 1
                        ? tr('{dish} and {count} more', {'dish': order.firstItem, 'count': order.itemCount - 1})
                        : order.firstItem!,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: text.bodySmall,
              ),
              const Spacer(),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      [
                        if (placed != null)
                          '${placed.day.toString().padLeft(2, '0')}/${placed.month.toString().padLeft(2, '0')}',
                        formatFc(order.totalCentimes ~/ 100),
                      ].join(' · '),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
                  FilledButton.tonal(
                    key: Key('order-again-reorder-${order.id}'),
                    onPressed: () {
                      HapticFeedback.mediumImpact();
                      reorderOrder(context, order);
                    },
                    style: FilledButton.styleFrom(minimumSize: const Size(0, 44), padding: const EdgeInsets.symmetric(horizontal: 14)),
                    child: Text(tr('Reorder')),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}


/// "Popular near you" (Home 2027, restaurants in the first screen): up to
/// eight restaurants that deliver to this address and can take an order
/// now, the quickest to arrive first and, among those, the most reviewed.
/// The list is already the server's answer for the customer's own location
/// (only branches that reach it, each with its time to this spot), so
/// nothing here guesses a distance. Hidden with fewer than two.
class HomePopularNearYou extends StatelessWidget {
  const HomePopularNearYou({super.key, this.onSeeAll});

  /// "See all": the full list further down Home.
  final VoidCallback? onSeeAll;

  /// The order of the row: arrival time in 10-minute steps, then reviews,
  /// then rating, then name, so the same list always gives the same row.
  static List<Restaurant> pick(List<Restaurant> all) {
    final open = all.where((r) => r.canOrder).toList()
      ..sort((a, b) {
        final byTime = (a.etaMinutes ~/ 10).compareTo(b.etaMinutes ~/ 10);
        if (byTime != 0) return byTime;
        final byReviews = b.reviewCount.compareTo(a.reviewCount);
        if (byReviews != 0) return byReviews;
        final byRating = b.rating.compareTo(a.rating);
        if (byRating != 0) return byRating;
        return a.name.compareTo(b.name);
      });
    return open.take(8).toList();
  }

  @override
  Widget build(BuildContext context) {
    final catalogue = CustomerServices.instance.catalogue;
    return ListenableBuilder(
      listenable: catalogue,
      builder: (context, _) {
        final picked = pick(catalogue.restaurants);
        if (picked.length < 2) return const SizedBox.shrink();
        const cardWidth = 240.0;
        // Extra room at large type: the name, the facts and the offer wrap
        // in a card 240 wide (Home at 320 px and 200%).
        final height = _railHeight(context, cardWidth * 9 / 16 + 92) + (textScaleOf(context).clamp(1.0, 2.0) - 1.0) * 80;
        return _section(
          children: [
            HomeSectionHeader(title: tr('Popular near you'), onSeeAll: onSeeAll),
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              key: const Key('home-popular-near-you'),
              height: height,
              child: ListView.separated(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                itemCount: picked.length,
                separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.stackMd),
                itemBuilder: (context, i) => SizedBox(
                  width: cardWidth,
                  child: _PopularCard(restaurant: picked[i]),
                ),
              ),
            ),
          ],
        );
      },
    );
  }
}

/// One restaurant in "Popular near you": its photo, then the name, the
/// rating, time and fee line, and its best offer.
class _PopularCard extends StatelessWidget {
  const _PopularCard({required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final r = restaurant;
    return InkWell(
      key: Key('home-popular-${r.id}'),
      borderRadius: TastyRadii.mdRadius,
      onTap: () => openRestaurant(context, r),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          // Takes whatever height the name, facts and offer leave, so large
          // type shrinks the photo rather than overflowing the rail.
          Expanded(
            child: ClipRRect(
              borderRadius: TastyRadii.mdRadius,
              child: Stack(
                fit: StackFit.expand,
                children: [
                  RestaurantCover(restaurant: r, width: 480, showLogo: false),
                  Positioned(top: 2, right: 2, child: FavouriteHeart(restaurant: r, onPhoto: true)),
                ],
              ),
            ),
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(r.name, style: text.titleSmall, maxLines: 1, overflow: TextOverflow.ellipsis),
          const SizedBox(height: 2),
          RestaurantFactsLine(restaurant: r),
          if (r.offers.isNotEmpty) OfferLabel(offers: r.offers, maxLines: 2),
        ],
      ),
    );
  }
}
