import 'package:flutter/foundation.dart';

import '../domain/models/branch_status.dart';
import '../domain/models/browse_models.dart';
import '../domain/models/catalogue_models.dart';
import '../widgets/eta_window_text.dart';
import '../widgets/tasty_brand_logos.dart';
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
    this.branchStatus,
    this.coverUrl,
    this.coverSizes = const [],
    this.logoUrl,
    this.closedLook = 'banner',
    this.busyLook = 'banner',
    this.cuisineCodes = const [],
    this.deliveryFeeCentimes,
    this.freeDelivery = false,
    this.freeDeliveryOverCentimes,
    this.minimumOrderCentimes,
    this.smallOrderThresholdCentimes,
    this.smallOrderFeeCentimes,
    this.popularItemIds = const [],
    this.offers = const [],
    this.deals = const [],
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

  /// "Burger Lab · Gombe": the name with the branch, so two branches of one
  /// restaurant can be told apart on offer cards and in the bag (staging QA
  /// P11). Just the name when there is no branch name, or it repeats it.
  String get nameWithBranch => labelWithBranch(name, branchName);

  /// The same for any name and branch.
  static String labelWithBranch(String name, String? branch) {
    final b = branch?.trim() ?? '';
    if (b.isEmpty || b.toLowerCase() == name.trim().toLowerCase()) return name;
    return '$name · $b';
  }

  /// Open right now, decided by the backend in the branch's own timezone.
  final bool isOpen;

  /// Coverage, opening hours and restaurant status already combined. Rendered,
  /// never recomputed here.
  final bool orderable;

  final bool promoted;

  /// The server's state for this branch (customer app audit P0 item 1), when
  /// it came from the backend.
  final BranchStatus? branchStatus;

  /// Open, busy, paused, closed...: the server's word, or worked out from
  /// [isOpen] and [orderable] for a storefront that has none.
  BranchStatus get status => branchStatus ?? BranchStatus.derive(isOpen: isOpen, orderable: orderable);

  /// Whether an order can be placed now. Busy counts: it is only slower.
  bool get canOrder => status.canOrder;

  /// The same storefront with another state, such as "not delivering to
  /// your address" once its menu was refused for that reason.
  Restaurant withStatus(BranchStatus next) => Restaurant(
        id: id,
        name: name,
        cuisine: cuisine,
        district: district,
        heroImage: heroImage,
        rating: rating,
        reviewCount: reviewCount,
        etaMinutes: etaMinutes,
        deliveryFee: deliveryFee,
        priceLevel: priceLevel,
        menu: menu,
        tags: tags,
        freeDeliveryMinimum: freeDeliveryMinimum,
        assetKey: assetKey,
        branchId: branchId,
        branchName: branchName,
        isOpen: isOpen,
        orderable: orderable,
        promoted: promoted,
        combos: combos,
        currency: currency,
        branchStatus: next,
        coverUrl: coverUrl,
        coverSizes: coverSizes,
        logoUrl: logoUrl,
        closedLook: closedLook,
        busyLook: busyLook,
        cuisineCodes: cuisineCodes,
        deliveryFeeCentimes: deliveryFeeCentimes,
        freeDelivery: freeDelivery,
        freeDeliveryOverCentimes: freeDeliveryOverCentimes,
        minimumOrderCentimes: minimumOrderCentimes,
        smallOrderThresholdCentimes: smallOrderThresholdCentimes,
        smallOrderFeeCentimes: smallOrderFeeCentimes,
        popularItemIds: popularItemIds,
        offers: offers,
        deals: deals,
      );

  final String name;
  final String cuisine;
  final String district;
  final String heroImage;
  final double rating;
  final int reviewCount;

  /// The backend's estimate in minutes, 0 for none; shown as a window
  /// ("25–35 min") by [etaRange].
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

  /// The cover photo the restaurant uploaded (the branch's own when it has
  /// one), and its stored sizes; null and empty when it has none, and the
  /// screens then show a food photo for its cuisine (see RestaurantCover).
  final String? coverUrl;
  final List<ImageSize> coverSizes;

  /// The logo the restaurant uploaded, shown on its cover. A bundled one
  /// ([logoAsset]) is used when it has not uploaded any.
  final String? logoUrl;

  /// How the restaurant chose to be shown while closed: `banner` (the
  /// message at the top) or `greyed` (the page greyed with a card).
  final String closedLook;

  /// How it chose to be shown while busy: `banner` or `badge` (a small
  /// label by its name).
  final String busyLook;

  /// The cuisine codes from TastyLife's list ("burgers", "lebanese"...), to
  /// choose the food photo shown when there is no cover.
  final List<String> cuisineCodes;

  /// The cover at about [width] logical pixels: 600 for a card, 1200 for the
  /// restaurant page.
  String? coverFor(double width) => ImageSize.pick(coverSizes, width, fallback: coverUrl);

  /// Order subtotal (in USD) above which delivery is free for this restaurant.
  final double freeDeliveryMinimum;

  /// The delivery fee to the chosen address in centimes, before any
  /// busy-time fee; 0 for free delivery, or null when the API did not say
  /// (HungerStation plan F3). Nothing is shown then.
  final int? deliveryFeeCentimes;

  /// Delivery to the chosen point costs nothing.
  final bool freeDelivery;

  /// The subtotal (centimes) from which delivery is free, or null.
  final int? freeDeliveryOverCentimes;

  /// The smallest order the branch takes, when it has one.
  final int? minimumOrderCentimes;

  /// Below this subtotal (centimes) a small-order fee applies, or null
  /// (plan R2).
  final int? smallOrderThresholdCentimes;
  final int? smallOrderFeeCentimes;

  /// The branch's most ordered dishes, by id, most ordered first (plan R4).
  /// Empty when the API did not say.
  final List<String> popularItemIds;

  /// Advertised discount codes open to it now, best first (plan F4,
  /// "Deals"). Empty when it has none: the row and the menu then show none.
  final List<StorefrontOffer> offers;

  /// Offers the restaurant runs itself, applied at checkout without a code
  /// (restaurant portal "Offers"; close-out).
  final List<RestaurantDeal> deals;

  /// Something on: a code, an offer of its own, free delivery, or a
  /// promotion.
  bool get hasDeal => offers.isNotEmpty || deals.isNotEmpty || freeDelivery || promoted;

  /// The same storefront with these offers of its own.
  Restaurant withDeals(List<RestaurantDeal> next) => Restaurant(
        id: id,
        name: name,
        cuisine: cuisine,
        district: district,
        heroImage: heroImage,
        rating: rating,
        reviewCount: reviewCount,
        etaMinutes: etaMinutes,
        deliveryFee: deliveryFee,
        priceLevel: priceLevel,
        menu: menu,
        tags: tags,
        freeDeliveryMinimum: freeDeliveryMinimum,
        assetKey: assetKey,
        branchId: branchId,
        branchName: branchName,
        isOpen: isOpen,
        orderable: orderable,
        promoted: promoted,
        combos: combos,
        currency: currency,
        branchStatus: branchStatus,
        coverUrl: coverUrl,
        coverSizes: coverSizes,
        logoUrl: logoUrl,
        closedLook: closedLook,
        busyLook: busyLook,
        cuisineCodes: cuisineCodes,
        deliveryFeeCentimes: deliveryFeeCentimes,
        freeDelivery: freeDelivery,
        freeDeliveryOverCentimes: freeDeliveryOverCentimes,
        minimumOrderCentimes: minimumOrderCentimes,
        smallOrderThresholdCentimes: smallOrderThresholdCentimes,
        smallOrderFeeCentimes: smallOrderFeeCentimes,
        popularItemIds: popularItemIds,
        offers: offers,
        deals: next,
      );

  /// False when nobody has rated it - every restaurant from the API, which
  /// has no ratings. Screens then show no stars rather than a number.
  bool get hasRating => rating > 0;

  /// "25–35 min" (HungerStation plan F2), worked out by [EtaWindow] like
  /// every other window. Nothing invented when the backend gave no estimate
  /// (audit N-08): checkout shows the branch's own figure.
  String get etaRange => EtaWindow.minutes(etaMinutes) ?? tr('Time shown at checkout');
}

/// Seed catalogue used across home, search, categories, and the restaurant
/// detail page. Lives in-memory so the demo is self-contained.
class RestaurantCatalog {
  RestaurantCatalog._();

  /// The four demo storefronts. No photographs (RM-39): screens show each
  /// one's logo on the brand colour, as they do for any restaurant without
  /// its own photos. Prices are the previous demo ranges and remain
  /// PLACEHOLDERS until the restaurants supply real pricing.
  static final List<Restaurant> all = [
    Restaurant(
      id: 'burger-lab',
      name: 'Burger Lab',
      cuisine: 'Burgers & Wings',
      district: 'Gombe',
      heroImage: '',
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
          image: '',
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
          image: '',
        ),
        MenuItem(
          id: 'bl-swiss-mushroom-burger',
          category: 'Burgers',
          name: 'Swiss Mushroom Burger',
          description: 'Swiss cheese, sauteed mushrooms, caramelised onion',
          price: 13.50,
          image: '',
          featured: true,
        ),
        MenuItem(
          id: 'bl-crispy-chicken-burger',
          category: 'Burgers',
          name: 'Crispy Chicken Burger',
          description: 'Buttermilk chicken, cheese, garlic mayo, fries',
          price: 11.50,
          image: '',
        ),
        MenuItem(
          id: 'bl-bone-in-wings',
          category: 'Wings',
          name: 'Bone-in Wings',
          description: 'Glazed wings, fries, three dips',
          price: 10.50,
          image: '',
          featured: true,
        ),
        MenuItem(
          id: 'bl-boneless-wings',
          category: 'Wings',
          name: 'Boneless Wings',
          description: 'Crispy boneless bites, BBQ and sweet chilli',
          price: 9.00,
          image: '',
        ),
        MenuItem(
          id: 'bl-buffalo-chicken-salad',
          category: 'Salads',
          name: 'Buffalo Chicken Salad',
          description: 'Buffalo chicken, blue cheese, bacon, ranch',
          price: 10.00,
          image: '',
        ),
      ],
    ),
    Restaurant(
      id: 'shawarmaman',
      name: 'Shawar’Mama',
      cuisine: 'Shawarma & Grills',
      district: 'Lingwala',
      heroImage: '',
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
          image: '',
          badge: 'SHARING',
          featured: true,
        ),
        MenuItem(
          id: 'sm-shawarma-boeuf-riz',
          category: 'Platters',
          name: 'Shawarma de bœuf sur son lit de riz',
          description: 'Beef shawarma, spiced rice, onion salad, sauce',
          price: 16.00,
          image: '',
          featured: true,
        ),
        MenuItem(
          id: 'sm-poulet-grille-riz',
          category: 'Platters',
          name: 'Poulet grillé avec du riz',
          description: 'Half grilled chicken, spiced rice, tomato sauce',
          price: 15.00,
          image: '',
        ),
        MenuItem(
          id: 'sm-sandwich-shawarma-poulet',
          category: 'Sandwiches',
          name: 'Sandwich shawarma poulet',
          description: 'Chicken shawarma, pickles, garlic sauce, saj bread',
          price: 7.50,
          image: '',
        ),
        MenuItem(
          id: 'sm-sandwich-chimichurri',
          category: 'Sandwiches',
          name: 'Sandwich au chimichurri',
          description: 'Steak, rocket, mustard, chimichurri, baguette',
          price: 12.00,
          image: '',
        ),
        MenuItem(
          id: 'sm-tacos-a-la-viande',
          category: 'Sandwiches',
          name: 'Tacos à la viande',
          description: 'Grilled beef tacos, cheese sauce, seasoned fries',
          price: 11.00,
          image: '',
        ),
        MenuItem(
          id: 'sm-tartine-halloumi',
          category: 'Sandwiches',
          name: 'Tartine halloumi',
          description: 'Grilled halloumi, tomato, pesto, toasted bread',
          price: 8.50,
          image: '',
        ),
        MenuItem(
          id: 'sm-salade-de-saumon',
          category: 'Salads',
          name: 'Salade de saumon',
          description: 'Smoked salmon, apple, walnut, parmesan, leaves',
          price: 12.50,
          image: '',
        ),
      ],
    ),
    Restaurant(
      id: 'nice-cream',
      name: 'N’ice Cream',
      cuisine: 'Ice Cream & Desserts',
      district: 'Gombe',
      heroImage: '',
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
          image: '',
          badge: 'SIGNATURE',
          featured: true,
        ),
        MenuItem(
          id: 'nc-speciale-aux-pistaches',
          category: 'Desserts',
          name: 'Spéciale aux pistaches',
          description: 'Pistachio cream crepe roll, crushed pistachios',
          price: 7.50,
          image: '',
          featured: true,
        ),
      ],
    ),
    Restaurant(
      id: 'chocolate-sarayi',
      name: 'Chocolate Sarayi',
      cuisine: 'Crepes & Waffles',
      district: 'Gombe',
      heroImage: '',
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
          image: '',
          badge: 'HOUSE FAVOURITE',
          featured: true,
        ),
        MenuItem(
          id: 'cs-crepe-fettuccine-crunch',
          category: 'Crepes',
          name: 'Crêpe fettuccine crunch',
          description: 'Ribboned crepe, praline crumble, ice cream',
          price: 10.50,
          image: '',
          featured: true,
        ),
        MenuItem(
          id: 'cs-crepe-roulee-speculoos',
          category: 'Crepes',
          name: 'Crêpe roulée aux spéculoos',
          description: 'Rolled crepe, speculoos spread, biscuit crumb',
          price: 9.00,
          image: '',
        ),
        MenuItem(
          id: 'cs-gaufre-aux-speculoos',
          category: 'Waffles',
          name: 'Gaufre aux spéculoos',
          description: 'Belgian waffle, speculoos crumble, white chocolate',
          price: 8.50,
          image: '',
        ),
        MenuItem(
          id: 'cs-gaufre-speciale',
          category: 'Waffles',
          name: 'Gaufre spéciale',
          description: 'Waffle, banana, chocolate drizzle, ice cream',
          price: 9.50,
          image: '',
        ),
        MenuItem(
          id: 'cs-gaufres-aux-oreos',
          category: 'Waffles',
          name: 'Gaufres aux Oreos',
          description: 'Waffle, chocolate spread, crushed Oreos',
          price: 9.00,
          image: '',
        ),
        MenuItem(
          id: 'cs-pancake-crunch',
          category: 'Pancakes',
          name: 'Pancake Crunch',
          description: 'Stacked pancakes, chocolate sauce, hazelnut crunch',
          price: 9.50,
          image: '',
        ),
        MenuItem(
          id: 'cs-pain-au-chocolat',
          category: 'Bakery',
          name: 'Pain au chocolat',
          description: 'All-butter viennoiserie, dark chocolate batons',
          price: 3.50,
          image: '',
        ),
        MenuItem(
          id: 'cs-saint-honore',
          category: 'Bakery',
          name: 'Saint honoré',
          description: 'Caramel choux, vanilla cream, puff pastry',
          price: 6.50,
          image: '',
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
