import 'package:flutter/material.dart';

import '../l10n/tr.dart';
import '../models/restaurant.dart';
import 'tasty_brand_logos.dart';
import 'tasty_food_image.dart';

/// A restaurant's cover photo with its logo on top (owner request, like
/// HungerStation): on the restaurant cards and the restaurant page header.
///
/// The cover is the one the restaurant uploaded (the branch's own when it has
/// one), at the size the space needs: about 600 pixels for a card, 1200 for
/// the page header. Without one - or while it cannot be loaded - a food photo
/// matching the restaurant's cuisine is shown instead ([CuisineArt]), never
/// the plain brand colour.
class RestaurantCover extends StatelessWidget {
  const RestaurantCover({
    super.key,
    required this.restaurant,
    this.width = 600,
    this.showLogo = true,
    this.logoSize = 44,
    this.logoInset = 10,
  });

  final Restaurant restaurant;

  /// How wide the picture is drawn, to choose the stored size.
  final double width;

  /// Whether the logo sits on the bottom-left corner of the cover.
  final bool showLogo;
  final double logoSize;
  final double logoInset;

  @override
  Widget build(BuildContext context) {
    final cover = restaurant.coverFor(width);
    final art = CuisineArt.forRestaurant(restaurant);

    // Decorative stand-in: not announced, it is not this restaurant's photo.
    Widget artImage() => Image.asset(
          art,
          key: Key('restaurant-cover-art-${restaurant.id}'),
          fit: BoxFit.cover,
          excludeFromSemantics: true,
          errorBuilder: (context, _, _) => TastyBrandPlaceholder(logoAsset: restaurant.logoAsset),
        );

    final picture = cover == null
        ? artImage()
        : Image.network(
            cover,
            key: Key('restaurant-cover-${restaurant.id}'),
            fit: BoxFit.cover,
            semanticLabel: tr('{name} cover photo', {'name': restaurant.name}),
            errorBuilder: (context, _, _) => artImage(),
          );

    return Stack(
      fit: StackFit.expand,
      children: [
        picture,
        if (showLogo)
          PositionedDirectional(
            start: logoInset,
            bottom: logoInset,
            child: RestaurantLogoBadge(
              restaurantId: restaurant.assetKey ?? restaurant.id,
              restaurantName: restaurant.name,
              logoUrl: restaurant.logoUrl,
              size: logoSize,
            ),
          ),
      ],
    );
  }
}

/// The food photo shown for a restaurant without a cover, chosen by its
/// cuisine (owner request): a burger place gets burgers, a crêperie gets
/// crêpes. Only the category art already bundled (see [TastyCategoryArt]).
class CuisineArt {
  CuisineArt._();

  static const String _dir = 'assets/restaurants';

  /// Cuisine code (ReferenceDataSeeder::CUISINES) or tag → photo.
  static const Map<String, String> byCode = <String, String>{
    'burgers': '$_dir/cheese-burger.jpg',
    'fast food': '$_dir/cheese-burger.jpg',
    'chicken': '$_dir/crispy-chicken-burger.jpg',
    'wings': '$_dir/crispy-chicken-burger.jpg',
    'shawarma': '$_dir/plateau-mix-shawarma.jpg',
    'lebanese': '$_dir/plateau-mix-shawarma.jpg',
    'levantine': '$_dir/plateau-mix-shawarma.jpg',
    'grill': '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    'grills': '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    'congolese': '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    'salads': '$_dir/buffalo-chicken-salad.jpg',
    'healthy': '$_dir/buffalo-chicken-salad.jpg',
    'desserts': '$_dir/tacos-glaces.jpg',
    'dessert': '$_dir/tacos-glaces.jpg',
    'ice cream': '$_dir/tacos-glaces.jpg',
    'crepes': '$_dir/crepe-au-chocolat.jpg',
    'waffles': '$_dir/crepe-au-chocolat.jpg',
    'breakfast': '$_dir/pain-au-chocolat.jpg',
    'cafe': '$_dir/pain-au-chocolat.jpg',
    'bakery': '$_dir/pain-au-chocolat.jpg',
  };

  /// For a cuisine with no photo of its own (pizza, seafood...): a plate of
  /// savoury food, always the same one for the same restaurant.
  static const List<String> savoury = <String>[
    '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    '$_dir/plateau-mix-shawarma.jpg',
    '$_dir/buffalo-chicken-salad.jpg',
    '$_dir/cheese-burger.jpg',
  ];

  static String forRestaurant(Restaurant restaurant) {
    for (final code in [...restaurant.cuisineCodes, ...restaurant.tags]) {
      final art = byCode[code.toLowerCase()];
      if (art != null) return art;
    }
    final key = restaurant.assetKey ?? restaurant.id;
    final pick = key.codeUnits.fold<int>(0, (sum, unit) => sum + unit) % savoury.length;
    return savoury[pick];
  }
}
