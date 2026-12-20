import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../domain/models/branch_status.dart';
import '../features/catalogue/branch_state_label.dart';
import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../screens/customer/restaurant_detail_screen.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';
import 'listenable_selector.dart';
import 'offer_label.dart';
import 'restaurant_cover.dart';
import 'tasty_brand_logos.dart';
import 'tasty_density.dart';

/// What a restaurant row says before the customer taps (HungerStation plan
/// idea 2): the rating, the time window and the fee. Only what the API sent:
/// a fact it did not send is left out, never guessed.
class RestaurantFacts {
  const RestaurantFacts._();

  /// "Free delivery" or "Delivery 2 000 FC", or null when the API did not
  /// say (plan F3). The busy-time fee is not in it; checkout adds that on a
  /// line of its own.
  static String? fee(Restaurant r) {
    if (isFree(r)) return tr('Free delivery');
    final fee = r.deliveryFeeCentimes;
    if (fee == null) return null;
    if (fee == 0) return tr('Free delivery');
    return tr('Delivery {amount}', {'amount': formatMoney(fee, r.currency)});
  }

  /// "Free delivery over 20 000 FC" when delivery is charged but free from
  /// some subtotal; null otherwise.
  static String? freeOver(Restaurant r) {
    final over = r.freeDeliveryOverCentimes;
    if (over == null || over <= 0 || isFree(r)) return null;
    return tr('Free delivery over {amount}', {'amount': formatMoney(over, r.currency)});
  }

  /// Delivery costs nothing to the customer's point: the API's
  /// `free_delivery`, or a fee of 0.
  static bool isFree(Restaurant r) => r.freeDelivery || r.deliveryFeeCentimes == 0;

  /// "4.6 (120)", or null when nobody has rated it.
  static String? rating(Restaurant r) {
    if (!r.hasRating) return null;
    final score = r.rating.toStringAsFixed(1);
    return r.reviewCount > 0 ? '$score (${r.reviewCount})' : score;
  }

  /// The whole line as one sentence, for a screen reader.
  static String spoken(Restaurant r) => [
        if (rating(r) != null) tr('Rated {rating}', {'rating': rating(r)}),
        r.etaRange,
        ?fee(r),
      ].join(', ');
}

/// "★ 4.6 (120) · 25–35 min · Delivery 2 000 FC", wrapping onto a second
/// line rather than cutting a word when the text is large. [onRatingTap]
/// makes the rating a button (the menu header's score sheet).
class RestaurantFactsLine extends StatelessWidget {
  const RestaurantFactsLine({super.key, required this.restaurant, this.style, this.onRatingTap});

  final Restaurant restaurant;
  final TextStyle? style;
  final VoidCallback? onRatingTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = style ?? Theme.of(context).textTheme.labelMedium;
    final rating = RestaurantFacts.rating(restaurant);
    final fee = RestaurantFacts.fee(restaurant);

    Widget dot() => Text(' · ', style: text?.copyWith(color: scheme.onSurfaceVariant));

    Widget ratingPart(String value) {
      final part = Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(Icons.star_rounded, size: 16, color: TastyColors.star),
          const SizedBox(width: 2),
          // Wraps rather than overflows at large text on a narrow phone.
          Flexible(child: Text(value, style: text)),
        ],
      );
      if (onRatingTap == null) return part;
      return Semantics(
        button: true,
        label: tr('Rated {rating}. Show ratings', {'rating': value}),
        excludeSemantics: true,
        child: InkWell(
          key: const Key('restaurant-rating'),
          borderRadius: TastyRadii.smRadius,
          onTap: onRatingTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 44, minWidth: 44),
            child: Align(widthFactor: 1, child: part),
          ),
        ),
      );
    }

    return Semantics(
      label: onRatingTap == null ? RestaurantFacts.spoken(restaurant) : null,
      excludeSemantics: onRatingTap == null,
      child: Wrap(
        key: const Key('restaurant-facts'),
        crossAxisAlignment: WrapCrossAlignment.center,
        children: [
          if (rating != null) ...[ratingPart(rating), dot()],
          Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.pedal_bike, size: 15, color: scheme.onSurfaceVariant),
              const SizedBox(width: 3),
              Flexible(child: Text(restaurant.etaRange, style: text)),
            ],
          ),
          if (fee != null) ...[
            dot(),
            Text(
              fee,
              key: const Key('restaurant-fee'),
              style: text?.copyWith(
                color: RestaurantFacts.isFree(restaurant) ? TastyColors.success : null,
                fontWeight: RestaurantFacts.isFree(restaurant) ? FontWeight.w700 : null,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// Opens the restaurant's menu.
void openRestaurant(BuildContext context, Restaurant restaurant) {
  HapticFeedback.lightImpact();
  Navigator.of(context).push(
    MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)),
  );
}

/// The restaurant's mark: its bundled logo, its own logo from the API, or
/// its first letter. Never another restaurant's.
class RestaurantMark extends StatelessWidget {
  const RestaurantMark({super.key, required this.restaurant, this.size = 64});

  final Restaurant restaurant;
  final double size;

  @override
  Widget build(BuildContext context) {
    final key = restaurant.assetKey ?? restaurant.id;
    if (TastyLogoAssets.logoForRestaurant(key) != null) {
      return RestaurantLogoBadge(restaurantId: key, restaurantName: restaurant.name, size: size);
    }
    final scheme = Theme.of(context).colorScheme;
    final letter = Container(
      width: size,
      height: size,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: scheme.onSurface.withValues(alpha: 0.15),
        borderRadius: BorderRadius.circular(size * 0.28),
      ),
      child: Text(
        restaurant.name.trim().isEmpty ? '?' : restaurant.name.trim().characters.first.toUpperCase(),
        style: Theme.of(context).textTheme.titleLarge?.copyWith(color: scheme.onSurfaceVariant, fontWeight: FontWeight.w800),
      ),
    );
    final url = restaurant.logoUrl;
    return Semantics(
      label: tr('{restaurantName} logo', {'restaurantName': restaurant.name}),
      image: true,
      excludeSemantics: true,
      child: url == null
          ? letter
          : ClipRRect(
              borderRadius: BorderRadius.circular(size * 0.28),
              child: Container(
                width: size,
                height: size,
                color: Colors.white,
                child: Image.network(url, fit: BoxFit.contain, errorBuilder: (_, _, _) => letter),
              ),
            ),
    );
  }
}

/// The favourite heart, at least 44 by 44, with an Undo on the message
/// (plan §3).
class FavouriteHeart extends StatelessWidget {
  const FavouriteHeart({super.key, required this.restaurant, this.onPhoto = false});

  final Restaurant restaurant;

  /// Drawn over a photo: white on a dark disc.
  final bool onPhoto;

  static void toggle(BuildContext context, Restaurant restaurant) {
    HapticFeedback.lightImpact();
    final cart = CartController.instance;
    final wasFavourite = cart.isFavorite(restaurant.id);
    cart.toggleFavorite(restaurant.id);
    final messenger = ScaffoldMessenger.maybeOf(context);
    messenger
      ?..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          key: const Key('favourite-snack'),
          content: Text(
            wasFavourite
                ? tr('Removed {name} from favourites', {'name': restaurant.name})
                : tr('Added {name} to favourites', {'name': restaurant.name}),
          ),
          behavior: SnackBarBehavior.floating,
          duration: const Duration(seconds: 4),
          action: SnackBarAction(
            label: tr('Undo'),
            onPressed: () {
              if (cart.isFavorite(restaurant.id) != wasFavourite) cart.toggleFavorite(restaurant.id);
            },
          ),
        ),
      );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ListenableSelector<bool>(
      listenable: CartController.instance,
      // Only this heart rebuilds, and only when it flips (audit CA-39).
      select: () => CartController.instance.isFavorite(restaurant.id),
      builder: (context, fav, _) => Semantics(
        button: true,
        label: fav ? tr('Remove from favourites') : tr('Add to favourites'),
        excludeSemantics: true,
        child: Material(
          color: onPhoto ? Colors.black.withValues(alpha: 0.35) : Colors.transparent,
          shape: const CircleBorder(),
          child: InkWell(
            key: Key('favourite-${restaurant.id}'),
            customBorder: const CircleBorder(),
            onTap: () => toggle(context, restaurant),
            child: SizedBox(
              width: 44,
              height: 44,
              child: Icon(
                fav ? Icons.favorite : Icons.favorite_border,
                color: fav ? TastyColors.brandOrange : (onPhoto ? Colors.white : scheme.onSurfaceVariant),
                size: 20,
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// One restaurant in a list (plan §3 `RestaurantRow`): the mark, the name,
/// the cuisines, the facts line, the offer label (plan F4), the state when
/// it is not simply open ("Closed now · opens at 18:00"), and the heart. The whole row opens the
/// menu, closed or not: a closed restaurant can still be browsed.
class RestaurantRow extends StatelessWidget {
  const RestaurantRow({super.key, required this.restaurant});

  final Restaurant restaurant;

  String get _subtitle => [restaurant.cuisine, restaurant.district].where((p) => p.trim().isNotEmpty).join(' · ');

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final closed = restaurant.status.state != BranchState.open;
    return Material(
      key: Key('restaurant-row-${restaurant.id}'),
      color: Colors.transparent,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () => openRestaurant(context, restaurant),
        child: Container(
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.cardRadius,
            boxShadow: TastyShadows.ambient,
          ),
          padding: const EdgeInsets.all(10),
          child: LayoutBuilder(
            builder: (context, constraints) {
              // Stacked on a narrow screen at a large text scale, where side by
              // side left the name a few letters wide.
              final compact = isCompactLayout(context, constraints.maxWidth + TastySpacing.marginPage * 2);
              final name = Text(restaurant.name, style: text.titleSmall);
              final details = <Widget>[
                if (_subtitle.isNotEmpty) ...[
                  const SizedBox(height: 2),
                  Text(_subtitle, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                ],
                if (closed) ...[
                  const SizedBox(height: 4),
                  BranchStateChip(status: restaurant.status),
                ],
                const SizedBox(height: 6),
                RestaurantFactsLine(restaurant: restaurant),
                // The best offer, when it has one (plan F4).
                if (restaurant.offers.isNotEmpty) OfferLabel(key: Key('offer-label-${restaurant.id}'), offers: restaurant.offers),
              ];
              if (compact) {
                return Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        RestaurantMark(restaurant: restaurant, size: 56),
                        const SizedBox(width: 12),
                        Expanded(child: name),
                        FavouriteHeart(restaurant: restaurant),
                      ],
                    ),
                    ...details,
                  ],
                );
              }
              return Row(
                children: [
                  RestaurantMark(restaurant: restaurant),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [name, ...details],
                    ),
                  ),
                  FavouriteHeart(restaurant: restaurant),
                ],
              );
            },
          ),
        ),
      ),
    );
  }
}

/// The roomier layout: the restaurant's photo (or its logo on the brand
/// colour) above the same details as [RestaurantRow].
class RestaurantCard extends StatelessWidget {
  const RestaurantCard({super.key, required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      key: Key('restaurant-card-${restaurant.id}'),
      color: Colors.transparent,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: () => openRestaurant(context, restaurant),
        child: Container(
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: TastyRadii.cardRadius,
            boxShadow: TastyShadows.ambient,
          ),
          clipBehavior: Clip.antiAlias,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              // Shorter than 16:9 (design benchmark, Dec 2026): about two
              // restaurants show on a phone screen instead of one.
              AspectRatio(
                aspectRatio: 2 / 1,
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    // The restaurant's cover at card size, or a photo for its
                    // cuisine, with its logo as a badge on the photo (design
                    // benchmark, Dec 2026, photo-first card).
                    RestaurantCover(restaurant: restaurant, width: 600, showLogo: false),
                    Positioned(top: 4, right: 4, child: FavouriteHeart(restaurant: restaurant, onPhoto: true)),
                    if (restaurant.offers.isNotEmpty)
                      Positioned(
                        top: 10,
                        left: 10,
                        child: Container(
                          key: Key('restaurant-card-deal-${restaurant.id}'),
                          width: 28,
                          height: 28,
                          decoration: BoxDecoration(
                            color: TastyColors.discountFor(Theme.of(context).brightness),
                            shape: BoxShape.circle,
                          ),
                          child: const Icon(Icons.percent_rounded, size: 16, color: Colors.white),
                        ),
                      ),
                    Positioned(
                      left: 12,
                      bottom: 10,
                      child: Container(
                        key: Key('restaurant-card-logo-${restaurant.id}'),
                        padding: const EdgeInsets.all(2),
                        decoration: BoxDecoration(
                          color: scheme.surfaceContainerLowest,
                          borderRadius: TastyRadii.mdRadius,
                        ),
                        child: RestaurantMark(restaurant: restaurant, size: 44),
                      ),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(restaurant.name, style: text.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
                          if (restaurant.cuisine.isNotEmpty || restaurant.district.isNotEmpty)
                            Text(
                              [restaurant.cuisine, restaurant.district].where((p) => p.trim().isNotEmpty).join(' · '),
                              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                            ),
                          if (restaurant.status.state != BranchState.open) ...[
                            const SizedBox(height: 4),
                            BranchStateChip(status: restaurant.status),
                          ],
                          const SizedBox(height: 4),
                          RestaurantFactsLine(restaurant: restaurant),
                          if (restaurant.offers.isNotEmpty)
                            OfferLabel(key: Key('offer-label-${restaurant.id}'), offers: restaurant.offers),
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
