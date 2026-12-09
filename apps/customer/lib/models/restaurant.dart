import 'package:flutter/foundation.dart';

import '../domain/models/catalogue_models.dart';
import '../widgets/tasty_brand_logos.dart';
import '../widgets/tasty_food_image.dart';
import 'menu_item.dart';
import '../l10n/tr.dart';

/// A storefront the customer can browse. Used by search, categories, and
/// restaurant detail so a single source of seed data drives the whole flow.
@immutable
class Restaurant {
  const Restaurant({
    required this.id,
    required this.name,
    required this.cuisine,
    required this.district,
    required this.heroImage,
    required this.rating,
    required this.reviewCount,
    required this.etaMinutes,
    required this.deliveryFee,
    required this.priceLevel,
    required this.menu,
    this.tags = const [],
    this.freeDeliveryMinimum = 15.0,
    this.assetKey,
    this.branchId,
    this.branchName,
    this.isOpen = true,
    this.orderable = true,
    this.promoted = false,
    this.combos = const [],
    this.currency = 'CDF',
  });

  /// The storefront's official logo asset.
  ///
  /// Resolved from [assetKey] when this restaurant came from the backend, and
  /// from [id] for the local demo catalogue. Keyed either way - never from the
  /// display name, which gets edited and translated and would take the logo
  /// with it.
  String? get logoAsset => TastyLogoAssets.logoForRestaurant(assetKey ?? id);

  /// The backend's identifier when this came from the backend, and the local
  /// catalogue id otherwise.
  final String id;

  /// The stable key the bundled logo and the local catalogue are looked up by.
  final String? assetKey;

  /// The branch that serves the chosen location. Everything that reaches the
  /// database - a menu request, a cart validation, an order - names this.
  final String? branchId;

  final String? branchName;

  /// Open right now, decided by the backend in the branch's own timezone.
  final bool isOpen;

  /// Coverage, opening hours and restaurant status already combined. Rendered,
  /// never recomputed here.
  final bool orderable;

  final bool promoted;
  final String name;
  final String cuisine;
  final String district;
  final String heroImage;
  final double rating;
  final int reviewCount;

  /// Lower bound of the ETA range in minutes; we display "${etaMinutes}–${etaMinutes+10} min".
  final int etaMinutes;
  final double deliveryFee;

  /// `$`, `$$`, or `$$$`.
  final String priceLevel;
  final List<MenuItem> menu;

  /// Lowercased category tags used for category / search filtering.
  final List<String> tags;

  /// Meal deals sold at one bundle price (audit G-125).
  final List<ComboDto> combos;

  /// The currency this branch's prices are in (audit G-40).
  final String currency;

  /// Order subtotal (in USD) above which delivery is free for this restaurant.
  final double freeDeliveryMinimum;

  /// False when nobody has rated it - every restaurant from the API, which
  /// has no ratings. Screens then show no stars rather than a number.
  bool get hasRating => rating > 0;

  /// Nothing invented when the backend gave no estimate (audit N-08):
  /// checkout shows the branch's own figure.
  String get etaRange =>
      etaMinutes > 0 ? '$etaMinutes–${etaMinutes + 10} min' : tr('Time shown at checkout');
}

/// Seed catalogue used across home, search, categories, and the restaurant
/// detail page. Lives in-memory so the demo is self-contained.
class RestaurantCatalog {
  RestaurantCatalog._();

  /// The four demo storefronts. Photography is local (see [TastyFoodAssets]);
  /// prices are the previous demo ranges and remain PLACEHOLDERS until the
  /// restaurants supply real pricing.
  static final List<Restaurant> all = [
    Restaurant(
      id: 'burger-lab',
      name: 'Burger Lab',
      cuisine: 'Burgers & Wings',
      district: 'Gombe',
      heroImage: TastyFoodAssets.cheeseBurgerEk,
      rating: 4.7,
      reviewCount: 940,
      etaMinutes: 15,
      deliveryFee: 2.00,
      priceLevel: '\$\$',
      tags: const ['burgers', 'wings', 'american', 'fast food', 'chicken'],
      menu: const [
        MenuItem(
          id: 'bl-cheese-burger-ek',
          category: 'Burgers',
          name: 'Cheese Burger EK',
          description: 'Double smash patty, molten cheddar, house sauce',
          price: 12.50,
          image: TastyFoodAssets.cheeseBurgerEk,
          badge: '#1 THIS MONTH',
          featured: true,
          modifiers: [
            ModifierGroup(
              name: 'How would you like it cooked?',
              required: true,
              options: [
                ModifierOption(name: 'Medium rare'),
                ModifierOption(name: 'Medium'),
                ModifierOption(name: 'Well done'),
              ],
            ),
            ModifierGroup(
              name: 'Add extras',
              multiSelect: true,
              maxSelect: 3,
              options: [
                ModifierOption(name: 'Extra cheese', priceDelta: 1.50),
                ModifierOption(name: 'Bacon', priceDelta: 2.50),
                ModifierOption(name: 'Fried egg', priceDelta: 1.50),
                ModifierOption(name: 'Jalapenos', priceDelta: 1.00),
              ],
            ),
          ],
        ),
        MenuItem(
          id: 'bl-cheese-burger',
          category: 'Burgers',
          name: 'Cheese Burger',
          description: 'Classic single patty, cheddar, lettuce, onion',
          price: 9.50,
          image: TastyFoodAssets.cheeseBurger,
        ),
        MenuItem(
          id: 'bl-swiss-mushroom-burger',
          category: 'Burgers',
          name: 'Swiss Mushroom Burger',
          description: 'Swiss cheese, sauteed mushrooms, caramelised onion',
          price: 13.50,
          image: TastyFoodAssets.swissMushroomBurger,
          featured: true,
        ),
        MenuItem(
          id: 'bl-crispy-chicken-burger',
          category: 'Burgers',
          name: 'Crispy Chicken Burger',
          description: 'Buttermilk chicken, cheese, garlic mayo, fries',
          price: 11.50,
          image: TastyFoodAssets.crispyChickenBurger,
        ),
        MenuItem(
          id: 'bl-bone-in-wings',
          category: 'Wings',
          name: 'Bone-in Wings',
          description: 'Glazed wings, fries, three dips',
          price: 10.50,
          image: TastyFoodAssets.boneInWings,
          featured: true,
        ),
        MenuItem(
          id: 'bl-boneless-wings',
          category: 'Wings',
          name: 'Boneless Wings',
          description: 'Crispy boneless bites, BBQ and sweet chilli',
          price: 9.00,
          image: TastyFoodAssets.bonelessWings,
        ),
        MenuItem(
          id: 'bl-buffalo-chicken-salad',
          category: 'Salads',
          name: 'Buffalo Chicken Salad',
          description: 'Buffalo chicken, blue cheese, bacon, ranch',
          price: 10.00,
          image: TastyFoodAssets.buffaloChickenSalad,
        ),
      ],
    ),
    Restaurant(
      id: 'shawarmaman',
      name: 'Shawar’Mama',
      cuisine: 'Shawarma & Grills',
      district: 'Lingwala',
      heroImage: TastyFoodAssets.plateauMixShawarma,
      rating: 4.8,
      reviewCount: 1310,
      etaMinutes: 20,
      deliveryFee: 1.50,
      priceLevel: '\$\$',
      tags: const ['shawarma', 'grills', 'levantine', 'sandwiches', 'chicken'],
      menu: const [
        MenuItem(
          id: 'sm-plateau-mix-shawarma',
          category: 'Platters',
          name: 'Plateau mix shawarma',
          description: 'Chicken and beef wraps, fries, pickles, garlic sauce',
          price: 22.00,
          image: TastyFoodAssets.plateauMixShawarma,
          badge: 'SHARING',
          featured: true,
        ),
        MenuItem(
          id: 'sm-shawarma-boeuf-riz',
          category: 'Platters',
          name: 'Shawarma de bœuf sur son lit de riz',
          description: 'Beef shawarma, spiced rice, onion salad, sauce',
          price: 16.00,
          image: TastyFoodAssets.shawarmaBoeufRiz,
          featured: true,
        ),
        MenuItem(
          id: 'sm-poulet-grille-riz',
          category: 'Platters',
          name: 'Poulet grillé avec du riz',
          description: 'Half grilled chicken, spiced rice, tomato sauce',
          price: 15.00,
          image: TastyFoodAssets.pouletGrilleRiz,
        ),
        MenuItem(
          id: 'sm-sandwich-shawarma-poulet',
          category: 'Sandwiches',
          name: 'Sandwich shawarma poulet',
          description: 'Chicken shawarma, pickles, garlic sauce, saj bread',
          price: 7.50,
          image: TastyFoodAssets.sandwichShawarmaPoulet,
        ),
        MenuItem(
          id: 'sm-sandwich-chimichurri',
          category: 'Sandwiches',
          name: 'Sandwich au chimichurri',
          description: 'Steak, rocket, mustard, chimichurri, baguette',
          price: 12.00,
          image: TastyFoodAssets.sandwichAuChimichurri,
        ),
        MenuItem(
          id: 'sm-tacos-a-la-viande',
          category: 'Sandwiches',
          name: 'Tacos à la viande',
          description: 'Grilled beef tacos, cheese sauce, seasoned fries',
          price: 11.00,
          image: TastyFoodAssets.tacosALaViande,
        ),
        MenuItem(
          id: 'sm-tartine-halloumi',
          category: 'Sandwiches',
          name: 'Tartine halloumi',
          description: 'Grilled halloumi, tomato, pesto, toasted bread',
          price: 8.50,
          image: TastyFoodAssets.tartineHalloumi,
        ),
        MenuItem(
          id: 'sm-salade-de-saumon',
          category: 'Salads',
          name: 'Salade de saumon',
          description: 'Smoked salmon, apple, walnut, parmesan, leaves',
          price: 12.50,
          image: TastyFoodAssets.saladeDeSaumon,
        ),
      ],
    ),
    Restaurant(
      id: 'nice-cream',
      name: 'N’ice Cream',
      cuisine: 'Ice Cream & Desserts',
      district: 'Gombe',
      heroImage: TastyFoodAssets.tacosGlaces,
      rating: 4.6,
      reviewCount: 410,
      etaMinutes: 15,
      deliveryFee: 2.00,
      priceLevel: '\$',
      tags: const ['dessert', 'ice cream', 'sweet', 'snacks'],
      menu: const [
        MenuItem(
          id: 'nc-tacos-glaces',
          category: 'Desserts',
          name: 'Tacos glacés',
          description: 'Ice cream tacos, pistachio cream, strawberries',
          price: 8.00,
          image: TastyFoodAssets.tacosGlaces,
          badge: 'SIGNATURE',
          featured: true,
        ),
        MenuItem(
          id: 'nc-speciale-aux-pistaches',
          category: 'Desserts',
          name: 'Spéciale aux pistaches',
          description: 'Pistachio cream crepe roll, crushed pistachios',
          price: 7.50,
          image: TastyFoodAssets.specialeAuxPistaches,
          featured: true,
        ),
      ],
    ),
    Restaurant(
      id: 'chocolate-sarayi',
      name: 'Chocolate Sarayi',
      cuisine: 'Crepes & Waffles',
      district: 'Gombe',
      heroImage: TastyFoodAssets.crepeAuChocolat,
      rating: 4.9,
      reviewCount: 1180,
      etaMinutes: 20,
      deliveryFee: 2.50,
      priceLevel: '\$\$',
      tags: const ['dessert', 'crepes', 'waffles', 'sweet', 'bakery'],
      menu: const [
        MenuItem(
          id: 'cs-crepe-au-chocolat',
          category: 'Crepes',
          name: 'Crêpe au chocolat',
          description: 'Folded crepe, milk and white chocolate drizzle',
          price: 7.50,
          image: TastyFoodAssets.crepeAuChocolat,
          badge: 'HOUSE FAVOURITE',
          featured: true,
        ),
        MenuItem(
          id: 'cs-crepe-fettuccine-crunch',
          category: 'Crepes',
          name: 'Crêpe fettuccine crunch',
          description: 'Ribboned crepe, praline crumble, ice cream',
          price: 10.50,
          image: TastyFoodAssets.crepeFettuccineCrunch,
          featured: true,
        ),
        MenuItem(
          id: 'cs-crepe-roulee-speculoos',
          category: 'Crepes',
          name: 'Crêpe roulée aux spéculoos',
          description: 'Rolled crepe, speculoos spread, biscuit crumb',
          price: 9.00,
          image: TastyFoodAssets.crepeRouleeAuxSpeculoos,
        ),
        MenuItem(
          id: 'cs-gaufre-aux-speculoos',
          category: 'Waffles',
          name: 'Gaufre aux spéculoos',
          description: 'Belgian waffle, speculoos crumble, white chocolate',
          price: 8.50,
          image: TastyFoodAssets.gaufreAuxSpeculoos,
        ),
        MenuItem(
          id: 'cs-gaufre-speciale',
          category: 'Waffles',
          name: 'Gaufre spéciale',
          description: 'Waffle, banana, chocolate drizzle, ice cream',
          price: 9.50,
          image: TastyFoodAssets.gaufreSpeciale,
        ),
        MenuItem(
          id: 'cs-gaufres-aux-oreos',
          category: 'Waffles',
          name: 'Gaufres aux Oreos',
          description: 'Waffle, chocolate spread, crushed Oreos',
          price: 9.00,
          image: TastyFoodAssets.gaufresAuxOreos,
        ),
        MenuItem(
          id: 'cs-pancake-crunch',
          category: 'Pancakes',
          name: 'Pancake Crunch',
          description: 'Stacked pancakes, chocolate sauce, hazelnut crunch',
          price: 9.50,
          image: TastyFoodAssets.pancakeCrunch,
        ),
        MenuItem(
          id: 'cs-pain-au-chocolat',
          category: 'Bakery',
          name: 'Pain au chocolat',
          description: 'All-butter viennoiserie, dark chocolate batons',
          price: 3.50,
          image: TastyFoodAssets.painAuChocolat,
        ),
        MenuItem(
          id: 'cs-saint-honore',
          category: 'Bakery',
          name: 'Saint honoré',
          description: 'Caramel choux, vanilla cream, puff pastry',
          price: 6.50,
          image: TastyFoodAssets.saintHonore,
        ),
      ],
    ),
  ];

  static Restaurant byId(String id) =>
      all.firstWhere((r) => r.id == id, orElse: () => all.first);

  static List<Restaurant> forTag(String tag) {
    final t = tag.toLowerCase();
    return all.where((r) => r.tags.any((x) => x.contains(t))).toList();
  }
}
