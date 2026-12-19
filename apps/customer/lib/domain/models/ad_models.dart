import 'package:flutter/foundation.dart';

import 'catalogue_models.dart';

/// Promoted banners on Home (owner request, like HungerStation): the
/// carousel at the top and the "Picked for you" row of restaurants, as
/// GET /customer/ads sends them for where the customer is.
@immutable
class PromotedBanners {
  const PromotedBanners({this.carousel = const [], this.pickedForYou = const [], this.orderTracking = const []});

  factory PromotedBanners.fromJson(Map<String, dynamic> json) => PromotedBanners(
        carousel: _list(json['home_carousel']),
        pickedForYou: _list(json['picked_for_you']),
        orderTracking: _list(json['order_tracking']),
      );

  static const empty = PromotedBanners();

  static List<PromotedBanner> _list(Object? raw) => ((raw as List?) ?? const [])
      .whereType<Map>()
      .map((e) => PromotedBanner.fromJson(e.cast<String, dynamic>()))
      .where((b) => b.id.isNotEmpty)
      .toList(growable: false);

  /// The carousel: banners with a picture, in the order the console set.
  final List<PromotedBanner> carousel;

  /// "Picked for you": restaurants, each with the restaurant attached.
  final List<PromotedBanner> pickedForYou;

  /// One card on the order tracking screen (design benchmark, Dec 2026).
  final List<PromotedBanner> orderTracking;

  bool get isEmpty => carousel.isEmpty && pickedForYou.isEmpty && orderTracking.isEmpty;
}

/// What a tap on a banner opens.
enum AdTargetType { restaurant, dish, cuisine, promoCode, appLink, unknown }

@immutable
class AdTarget {
  const AdTarget({
    required this.type,
    this.restaurantId,
    this.branchId,
    this.itemId,
    this.itemName,
    this.cuisineCode,
    this.cuisineName,
    this.promoCode,
    this.appPath,
  });

  factory AdTarget.fromJson(Map<String, dynamic> json) => AdTarget(
        type: switch (json['type']) {
          'restaurant' => AdTargetType.restaurant,
          'dish' => AdTargetType.dish,
          'cuisine' => AdTargetType.cuisine,
          'promo_code' => AdTargetType.promoCode,
          'app_link' => AdTargetType.appLink,
          _ => AdTargetType.unknown,
        },
        restaurantId: json['restaurant_id'] as String?,
        branchId: json['branch_id'] as String?,
        itemId: json['item_id'] as String?,
        itemName: json['item_name'] as String?,
        cuisineCode: json['cuisine_code'] as String?,
        cuisineName: json['cuisine_name'] as String?,
        promoCode: json['promo_code'] as String?,
        appPath: json['app_path'] as String?,
      );

  final AdTargetType type;
  final String? restaurantId;

  /// The branch that delivers to the customer, for a restaurant or dish.
  final String? branchId;
  final String? itemId;
  final String? itemName;
  final String? cuisineCode;
  final String? cuisineName;
  final String? promoCode;

  /// One of the app's screens: /rewards, /orders, /favourites, /search,
  /// /explore, /help.
  final String? appPath;
}

/// The restaurant a "Picked for you" banner (or a restaurant banner) shows.
@immutable
class AdRestaurant {
  const AdRestaurant({
    required this.id,
    required this.branchId,
    required this.name,
    this.orderable = true,
    this.cuisines = const [],
    this.coverUrl,
    this.coverSizes = const [],
    this.logoUrl,
  });

  factory AdRestaurant.fromJson(Map<String, dynamic> json) => AdRestaurant(
        id: json['id'] as String? ?? '',
        branchId: json['branch_id'] as String? ?? '',
        name: json['name'] as String? ?? '',
        orderable: json['orderable'] as bool? ?? true,
        cuisines: ((json['cuisines'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => CatalogueEntry.fromJson(e.cast<String, dynamic>()))
            .toList(growable: false),
        coverUrl: ImageSize.secureUrl(json['cover_url']),
        coverSizes: ImageSize.listFrom(json['cover_sizes']),
        logoUrl: ImageSize.secureUrl(json['logo_url']),
      );

  final String id;
  final String branchId;
  final String name;
  final bool orderable;
  final List<CatalogueEntry> cuisines;
  final String? coverUrl;
  final List<ImageSize> coverSizes;
  final String? logoUrl;
}

@immutable
class PromotedBanner {
  const PromotedBanner({
    required this.id,
    required this.title,
    required this.placement,
    required this.target,
    this.position = 0,
    this.imageUrl,
    this.imageSizes = const [],
    this.restaurant,
  });

  factory PromotedBanner.fromJson(Map<String, dynamic> json) => PromotedBanner(
        id: json['id'] as String? ?? '',
        title: json['title'] as String? ?? '',
        placement: json['placement'] as String? ?? '',
        position: (json['position'] as num?)?.toInt() ?? 0,
        imageUrl: ImageSize.secureUrl(json['image_url']),
        imageSizes: ImageSize.listFrom(json['image_sizes']),
        target: json['target'] is Map
            ? AdTarget.fromJson((json['target'] as Map).cast<String, dynamic>())
            : const AdTarget(type: AdTargetType.unknown),
        restaurant: json['restaurant'] is Map
            ? AdRestaurant.fromJson((json['restaurant'] as Map).cast<String, dynamic>())
            : null,
      );

  final String id;

  /// What the picture says, read aloud by screen readers.
  final String title;
  final String placement;
  final int position;
  final String? imageUrl;
  final List<ImageSize> imageSizes;
  final AdTarget target;
  final AdRestaurant? restaurant;

  /// The banner picture at about [width] pixels; null for a "Picked for you"
  /// card without one (it shows the restaurant's cover).
  String? imageFor(double width) => ImageSize.pick(imageSizes, width, fallback: imageUrl);
}

/// A banner seen or tapped, sent back in batches to be counted.
enum AdEventKind { impression, tap }

@immutable
class AdEvent {
  const AdEvent(this.bannerId, this.kind);

  final String bannerId;
  final AdEventKind kind;

  Map<String, dynamic> toJson() => {'banner_id': bannerId, 'kind': kind.name};
}
