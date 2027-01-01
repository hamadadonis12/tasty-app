import 'package:flutter/foundation.dart';

import 'branch_status.dart';
import 'browse_models.dart';

/// A restaurant that can reach the chosen point, as the backend ranked it.
///
/// Identified by [slug] for anything the app looks up locally - bundled logos
/// and food photography - because a display name is not an identifier. It gets
/// renamed, re-cased and translated, and matching on it means the artwork
/// quietly disappears the day someone fixes an apostrophe.
@immutable
class ServiceableRestaurant {
  const ServiceableRestaurant({
    required this.id,
    required this.branchId,
    required this.slug,
    required this.name,
    required this.branchName,
    required this.isOpen,
    required this.orderable,
    required this.promoted,
    this.description,
    this.address,
    this.etaMinutes,
    this.nextOpeningAt,
    this.cuisines = const [],
    this.tags = const [],
    this.district,
    this.ratingAverage,
    this.ratingCount = 0,
    this.currency = 'CDF',
    this.branchState,
    this.coverUrl,
    this.coverSizes = const [],
    this.logoUrl,
    this.closedLook = 'banner',
    this.busyLook = 'banner',
    this.logoSizes = const [],
    this.deliveryFeeCentimes,
    this.freeDelivery = false,
    this.freeDeliveryOverCentimes,
    this.minimumOrderCentimes,
    this.smallOrderThresholdCentimes,
    this.smallOrderFeeCentimes,
    this.offers = const [],
    this.source,
  });

  /// A whole number from the API, or null when it sent none (or something
  /// else): a missing fee is shown as nothing, never guessed.
  static int? _centimes(Object? raw) => raw is num && raw >= 0 ? raw.round() : null;

  factory ServiceableRestaurant.fromJson(Map<String, dynamic> json) {
    final eta = json['eta'];
    final rating = (json['rating'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final district = (json['district'] as Map?)?.cast<String, dynamic>();

    return ServiceableRestaurant(
      id: json['id'] as String,
      branchId: json['branch_id'] as String,
      slug: json['slug'] as String? ?? '',
      name: json['name'] as String? ?? '',
      branchName: json['branch'] as String? ?? '',
      description: json['description'] as String?,
      address: json['address'] as String?,
      isOpen: json['is_open'] as bool? ?? false,
      orderable: json['orderable'] as bool? ?? false,
      promoted: json['promoted'] as bool? ?? false,
      etaMinutes: eta is num ? eta.round() : (eta is Map ? (eta['minutes'] as num?)?.round() : null),
      nextOpeningAt: json['next_opening_at'] as String?,
      cuisines: _entries(json['cuisines']),
      tags: _entries(json['tags']),
      district: district?['name'] as String?,
      ratingAverage: (rating['average'] as num?)?.toDouble(),
      ratingCount: (rating['count'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      // One state for the labels (customer app audit P0 item 1), or worked
      // out from the yes/no fields when the API sends none.
      branchState: json['state'] is Map ? BranchStatus.fromApi(json['state']) : null,
      // The cover photo (the branch's own when it has one) and the logo the
      // restaurant uploaded; none from an older API.
      coverUrl: ImageSize.secureUrl(json['cover_url']),
      coverSizes: ImageSize.listFrom(json['cover_sizes']),
      logoUrl: ImageSize.secureUrl(json['logo_url']),
      logoSizes: ImageSize.listFrom(json['logo_sizes']),
      // How the restaurant chose to be shown while closed or busy (owner
      // request); the message at the top from an older API.
      closedLook: _look(json['status_look'], 'closed', const ['banner', 'greyed']),
      busyLook: _look(json['status_look'], 'busy', const ['banner', 'badge']),
      // What delivery costs to the chosen address, when it is free, the
      // minimum and the small-order fee (HungerStation plan F3, R2). Each is
      // optional: an older API sends none, and the screens then say nothing.
      deliveryFeeCentimes: _centimes(json['delivery_fee_centimes']),
      freeDelivery: json['free_delivery'] == true,
      freeDeliveryOverCentimes: _centimes(json['free_delivery_over_centimes']),
      minimumOrderCentimes: _centimes(json['minimum_order_centimes']),
      smallOrderThresholdCentimes: _centimes(json['small_order_threshold_centimes']),
      smallOrderFeeCentimes: _centimes(json['small_order_fee_centimes']),
      // The advertised codes (plan F4, "Deals"); none from an older API.
      offers: StorefrontOffer.listFrom(json['offers']) ?? const [],
      source: json,
    );
  }

  static String _look(Object? raw, String key, List<String> allowed) {
    final value = raw is Map ? raw[key] : null;
    return value is String && allowed.contains(value) ? value : 'banner';
  }

  static List<CatalogueEntry> _entries(Object? raw) {
    return ((raw as List?) ?? const [])
        .whereType<Map>()
        .map((e) => CatalogueEntry.fromJson(e.cast<String, dynamic>()))
        .toList(growable: false);
  }

  final String id;
  final String branchId;
  final String slug;
  final String name;
  final String branchName;
  final String? description;
  final String? address;

  /// Open right now, in the branch's own timezone, decided by the backend.
  final bool isOpen;

  /// Coverage, opening hours and restaurant status already combined. The app
  /// renders this rather than deciding it.
  final bool orderable;

  final bool promoted;
  final int? etaMinutes;
  final String? nextOpeningAt;

  /// Cuisines and tags the restaurant chose from TastyLife's lists, already
  /// named in the customer's language (audit G-111).
  final List<CatalogueEntry> cuisines;
  final List<CatalogueEntry> tags;

  /// The branch's district (commune), when the restaurant set one.
  final String? district;

  /// The average of customers' ratings, or null when nobody has rated yet.
  final double? ratingAverage;
  final int ratingCount;

  /// The currency every price from this branch is in (audit G-40).
  final String currency;

  /// The API's `state`, when it sent one.
  final BranchStatus? branchState;

  /// The restaurant's cover photo and logo (owner request, like
  /// HungerStation), largest size first. Null and empty when it has none.
  final String? coverUrl;
  final List<ImageSize> coverSizes;
  final String? logoUrl;
  final List<ImageSize> logoSizes;

  /// How to show the restaurant while closed (`banner` or `greyed`) and
  /// busy (`banner` or `badge`), as it chose on its Listing page.
  final String closedLook;
  final String busyLook;

  /// The delivery fee to the chosen address, in centimes, before any
  /// busy-time fee; 0 is free delivery. Null when the API did not say.
  final int? deliveryFeeCentimes;

  /// Delivery to the chosen point costs nothing.
  final bool freeDelivery;

  /// The basket subtotal from which delivery is free, or null for none.
  final int? freeDeliveryOverCentimes;

  /// The smallest order the branch takes, when it has one.
  final int? minimumOrderCentimes;

  /// Below this food total a small-order fee of [smallOrderFeeCentimes]
  /// is added; null when there is none or the API did not say.
  final int? smallOrderThresholdCentimes;
  final int? smallOrderFeeCentimes;

  /// The advertised discount codes open to this branch now, best first
  /// (plan F4, "Deals"). Empty when it has none, or the API sent none.
  final List<StorefrontOffer> offers;

  /// The API's row as it came, so the last list can be kept on the phone
  /// and shown at once on the next launch (plan F8). Null when the row was
  /// built in code.
  final Map<String, dynamic>? source;

  /// Open, busy, paused, closed... as the server decided it, or worked out
  /// from is_open, orderable and next_opening_at for an API without it.
  BranchStatus get status =>
      branchState ??
      BranchStatus.derive(
        isOpen: isOpen,
        orderable: orderable,
        opensAt: DateTime.tryParse(nextOpeningAt ?? ''),
      );
}

/// One stored size of an uploaded picture (a cover, a logo, a banner), as the
/// API sends it: the same picture as JPEG and WebP.
@immutable
class ImageSize {
  const ImageSize({required this.width, required this.height, this.jpeg, this.webp});

  factory ImageSize.fromJson(Map<String, dynamic> json) => ImageSize(
        width: (json['width'] as num?)?.toInt() ?? 0,
        height: (json['height'] as num?)?.toInt() ?? 0,
        jpeg: secureUrl(json['jpeg']),
        webp: secureUrl(json['webp']),
      );

  final int width;
  final int height;
  final String? jpeg;
  final String? webp;

  /// WebP when there is one (smaller), JPEG otherwise.
  String? get url => webp ?? jpeg;

  /// An https address, or null. A picture is only ever loaded over https.
  static String? secureUrl(Object? raw) => raw is String && raw.startsWith('https://') ? raw : null;

  static List<ImageSize> listFrom(Object? raw) => ((raw as List?) ?? const [])
      .whereType<Map>()
      .map((e) => ImageSize.fromJson(e.cast<String, dynamic>()))
      .where((s) => s.width > 0 && s.url != null)
      .toList(growable: false);

  /// The smallest size at least [width] pixels wide (the largest when none
  /// is that wide), so a 600-pixel card never downloads the 1200 one.
  static String? pick(List<ImageSize> sizes, double width, {String? fallback}) {
    if (sizes.isEmpty) return fallback;
    final sorted = [...sizes]..sort((a, b) => a.width.compareTo(b.width));
    for (final size in sorted) {
      if (size.width >= width) return size.url;
    }
    return sorted.last.url;
  }
}

/// A cuisine or tag: a stable code to match on and a name to show.
@immutable
class CatalogueEntry {
  const CatalogueEntry({required this.code, required this.name});

  factory CatalogueEntry.fromJson(Map<String, dynamic> json) =>
      CatalogueEntry(code: json['code'] as String? ?? '', name: json['name'] as String? ?? '');

  final String code;
  final String name;
}

/// When a dish or category is served, in the branch's local time.
/// Monday is 0 (audit G-125).
@immutable
class ServingTime {
  const ServingTime({required this.weekday, required this.startsAt, required this.endsAt});

  factory ServingTime.fromJson(Map<String, dynamic> json) => ServingTime(
        weekday: (json['weekday'] as num?)?.toInt() ?? 0,
        startsAt: json['starts_at'] as String? ?? '',
        endsAt: json['ends_at'] as String? ?? '',
      );

  final int weekday;
  final String startsAt;
  final String endsAt;
}

/// A meal deal sold at one bundle price (audit G-125).
@immutable
class ComboDto {
  const ComboDto({
    required this.id,
    required this.name,
    required this.priceCentimes,
    required this.items,
    this.description,
    this.parts = const [],
    this.separatePriceCentimes,
  });

  factory ComboDto.fromJson(Map<String, dynamic> json) {
    final rows = ((json['items'] as List?) ?? const []).whereType<Map>().toList(growable: false);
    return ComboDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      description: json['description'] as String?,
      priceCentimes: (json['price_centimes'] as num?)?.toInt() ?? 0,
      items: rows
          .map((e) {
            final quantity = (e['quantity'] as num?)?.toInt() ?? 1;
            final name = e['name'] as String? ?? '';
            return quantity > 1 ? '$quantity × $name' : name;
          })
          .toList(growable: false),
      parts: [
        for (final e in rows)
          if (e['item_id'] is String) (e['item_id'] as String, (e['quantity'] as num?)?.toInt() ?? 1),
      ],
      // Sent by a server that works the saving out (staging QA S4); absent
      // from an older one, when the app adds up the menu itself.
      separatePriceCentimes: (json['separate_price_centimes'] as num?)?.toInt(),
    );
  }

  final String id;
  final String name;
  final String? description;
  final int priceCentimes;

  /// What is in it, ready to show ("2 × Fries").
  final List<String> items;

  /// (menu item id, how many), to price the dishes bought one by one.
  final List<(String, int)> parts;

  /// What the dishes cost bought one by one, when the server said.
  final int? separatePriceCentimes;

  /// What the dishes cost one by one (staging QA S4): the server's figure,
  /// or the menu's prices added up ([priceOf] gives a dish's price, or
  /// null when it is not on the menu). Null when it cannot be known.
  int? separateTotal(int? Function(String itemId) priceOf) {
    final told = separatePriceCentimes;
    if (told != null && told > 0) return told;
    if (parts.isEmpty) return null;
    var total = 0;
    for (final (id, quantity) in parts) {
      final price = priceOf(id);
      if (price == null) return null;
      total += price * (quantity < 1 ? 1 : quantity);
    }
    return total;
  }
}

@immutable
class BranchMenu {
  const BranchMenu({
    required this.restaurantId,
    required this.restaurantName,
    required this.branchId,
    required this.branchName,
    required this.categories,
    this.description,
    this.address,
    this.preparationMinutes,
    this.combos = const [],
    this.currency = 'CDF',
    this.status,
    this.phone,
    this.openingHours = const [],
    this.minimumOrderCentimes,
    this.deliveryFeeFromCentimes,
    this.cuisines = const [],
    this.popularItemIds = const [],
    this.offers,
    this.deals = const [],
  });

  factory BranchMenu.fromJson(Map<String, dynamic> json) {
    final restaurant = (json['restaurant'] as Map?)?.cast<String, dynamic>() ?? const {};
    final branch = (json['branch'] as Map?)?.cast<String, dynamic>() ?? const {};

    return BranchMenu(
      restaurantId: restaurant['id'] as String? ?? '',
      restaurantName: restaurant['name'] as String? ?? '',
      description: restaurant['description'] as String?,
      branchId: branch['id'] as String? ?? '',
      branchName: branch['name'] as String? ?? '',
      address: branch['address'] as String?,
      preparationMinutes: branch['preparation_minutes'] as int?,
      currency: branch['currency'] as String? ?? 'CDF',
      // The restaurant page's Info tab (TL-029). Each is optional: a row
      // with nothing to say is not shown.
      phone: (branch['phone'] as String?)?.trim(),
      openingHours: ((branch['opening_hours'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => OpeningHours.fromJson(e.cast<String, dynamic>()))
          .whereType<OpeningHours>()
          .toList(growable: false),
      minimumOrderCentimes: branch['minimum_order_centimes'] as int?,
      deliveryFeeFromCentimes: branch['delivery_fee_from_centimes'] as int?,
      cuisines: ((restaurant['cuisines'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => CatalogueEntry.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      // Worked out on every request, so fresher than the restaurant list.
      // Null from an API that sends neither a state nor busy mode.
      status: branch['state'] is Map || branch['busy'] == true
          ? BranchStatus.fromApi(branch['state'], busy: branch['busy'] == true)
          : null,
      combos: ((json['combos'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ComboDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      categories: ((json['categories'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => MenuCategoryDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      // The branch's most ordered dishes, most ordered first (HungerStation
      // plan R4). Empty, or absent from an older API: no Popular section.
      popularItemIds: ((json['popular_item_ids'] as List?) ?? const [])
          .whereType<String>()
          .where((id) => id.isNotEmpty)
          .toList(growable: false),
      // The advertised codes, worked out on every request (plan F4); null
      // from an older API, so the restaurant list's offers stand.
      offers: StorefrontOffer.listFrom(restaurant['offers']),
      // The restaurant's own offers usable now (close-out), worked out on
      // every request like the state.
      deals: RestaurantDeal.listFrom(json['offers']),
    );
  }

  final String restaurantId;
  final String restaurantName;
  final String? description;
  final String branchId;
  final String branchName;
  final String? address;
  final int? preparationMinutes;
  final List<MenuCategoryDto> categories;
  final List<ComboDto> combos;
  final String currency;

  /// The branch's state when the menu was read (customer app audit P0 item 1).
  final BranchStatus? status;

  /// The restaurant's public phone number, when the API sends one (TL-029).
  final String? phone;

  /// When the branch is open, by day, in its own time (TL-029).
  final List<OpeningHours> openingHours;

  /// The smallest order the branch takes, when it has one.
  final int? minimumOrderCentimes;

  /// The lowest delivery fee, shown as "from" (the real one is priced at
  /// checkout for the address).
  final int? deliveryFeeFromCentimes;

  /// The restaurant's cuisines, in the customer's language.
  final List<CatalogueEntry> cuisines;

  /// The public ids of the branch's most ordered dishes, most ordered first.
  final List<String> popularItemIds;

  /// The advertised codes (plan F4), or null when the API did not say.
  final List<StorefrontOffer>? offers;

  /// The restaurant's own offers usable now at this branch (close-out).
  final List<RestaurantDeal> deals;

  Iterable<MenuItemDto> get allItems => categories.expand((c) => c.items);

  MenuItemDto? itemById(String id) {
    for (final item in allItems) {
      if (item.id == id) return item;
    }
    return null;
  }

  /// The meal deal with this id, if the branch still sells it (audit G-125).
  ComboDto? comboById(String id) {
    for (final combo in combos) {
      if (combo.id == id) return combo;
    }
    return null;
  }
}

/// One opening period of a branch: a day (1 Monday ... 7 Sunday) and two
/// times as the branch's clock shows them ("08:00", "22:00").
@immutable
class OpeningHours {
  const OpeningHours({required this.day, required this.opens, required this.closes});

  /// Null for an entry without a day 1-7 or without both times.
  static OpeningHours? fromJson(Map<String, dynamic> json) {
    final day = json['day'];
    final opens = json['opens'];
    final closes = json['closes'];
    if (day is! int || day < 1 || day > 7 || opens is! String || closes is! String) return null;
    if (opens.isEmpty || closes.isEmpty) return null;
    return OpeningHours(day: day, opens: opens, closes: closes);
  }

  final int day;
  final String opens;
  final String closes;
}

@immutable
class MenuCategoryDto {
  const MenuCategoryDto({required this.id, required this.name, required this.items});

  factory MenuCategoryDto.fromJson(Map<String, dynamic> json) {
    return MenuCategoryDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      items: ((json['items'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => MenuItemDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String name;
  final List<MenuItemDto> items;
}

@immutable
/// One of a dish's most chosen option sets ("quick choices", Home 2027).
@immutable
class QuickChoice {
  const QuickChoice({required this.modifierIds, this.orderCount});

  factory QuickChoice.fromJson(Map<String, dynamic> json) => QuickChoice(
        modifierIds: ((json['modifier_ids'] as List?) ?? const []).whereType<String>().toList(growable: false),
        orderCount: (json['order_count'] as num?)?.toInt(),
      );

  final List<String> modifierIds;
  final int? orderCount;
}

class MenuItemDto {
  const MenuItemDto({
    required this.id,
    required this.name,
    required this.priceCentimes,
    required this.available,
    required this.modifierGroups,
    this.assetKey,
    this.description,
    this.imageUrl,
    this.availability,
    this.outOfStockUntil,
    this.allergens = const [],
    this.dietary = const [],
    this.markCodes = const [],
    this.photoUrls = const [],
    this.servingTimes = const [],
    this.availableFrom,
    this.orderCount,
    this.quickChoices = const [],
    this.compareAtCentimes,
    this.oftenWith = const [],
  });

  factory MenuItemDto.fromJson(Map<String, dynamic> json) {
    return MenuItemDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      assetKey: json['asset_key'] as String?,
      description: json['description'] as String?,
      priceCentimes: json['price_centimes'] as int? ?? 0,
      imageUrl: json['image_url'] as String?,
      available: json['available'] as bool? ?? true,
      availability: json['availability'] as String?,
      outOfStockUntil: json['out_of_stock_until'] as String?,
      availableFrom: DateTime.tryParse(json['available_from'] as String? ?? ''),
      allergens: _labels(json['allergens']),
      dietary: _labels(json['dietary']),
      markCodes: [..._codes(json['allergens']), ..._codes(json['dietary'])],
      photoUrls: ((json['photos'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => e['url'])
          .whereType<String>()
          .where((url) => url.startsWith('https://'))
          .toList(growable: false),
      servingTimes: ((json['serving_times'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ServingTime.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      modifierGroups: ((json['modifier_groups'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ModifierGroupDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      orderCount: (json['order_count'] as num?)?.toInt(),
      compareAtCentimes: (json['compare_at_centimes'] as num?)?.toInt(),
      oftenWith: ((json['often_with'] as List?) ?? const []).whereType<String>().toList(),
      quickChoices: ((json['quick_choices'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => QuickChoice.fromJson(e.cast<String, dynamic>()))
          .where((c) => c.modifierIds.isNotEmpty)
          .toList(growable: false),
    );
  }

  final String id;
  final String name;

  /// "1,000+ orders": a round figure from the server, null under 10.
  final int? orderCount;

  /// The price before a discount, shown crossed out; only sent when it is
  /// above today's price.
  final int? compareAtCentimes;

  /// "Often ordered with": ids of other dishes on this menu that were in the
  /// same orders most often, most first, at most three.
  final List<String> oftenWith;

  /// The option sets customers chose most for this dish.
  final List<QuickChoice> quickChoices;

  /// The stable handle the app looks its bundled photograph up by.
  ///
  /// Keyed rather than name-matched: a display name is presentation, and
  /// matching on one means the picture disappears the day somebody fixes an
  /// apostrophe. Null for an item the backend has no bundled artwork for.
  final String? assetKey;

  final String? description;
  final int priceCentimes;

  /// Absent for the demo catalogue, which ships its photography as bundled
  /// assets. A network image is not substituted: the ordering journey has to
  /// render on a slow connection.
  final String? imageUrl;

  final bool available;
  final String? availability;
  final String? outOfStockUntil;
  final List<ModifierGroupDto> modifierGroups;

  /// Allergens and dietary marks, already worded in the customer's language
  /// by the backend (audit G-125).
  final List<String> allergens;
  final List<String> dietary;

  /// The same marks as codes (peanuts, halal, contains_pork...), to check a
  /// dish against the customer's dietary preferences (TL-005).
  final List<String> markCodes;

  /// Photos beyond the cover.
  final List<String> photoUrls;

  /// When it is served; empty means whenever the branch is open.
  final List<ServingTime> servingTimes;

  /// In stock but not served at this hour: when it next is (customer app
  /// audit P0 item 3).
  final DateTime? availableFrom;

  /// Sold out (or out of stock), as opposed to not served at this hour.
  bool get soldOut => !available && availableFrom == null;

  static List<String> _codes(Object? raw) {
    return ((raw as List?) ?? const [])
        .whereType<Map>()
        .map((e) => e['code'])
        .whereType<String>()
        .toList(growable: false);
  }

  static List<String> _labels(Object? raw) {
    return ((raw as List?) ?? const [])
        .whereType<Map>()
        .map((e) => e['label'])
        .whereType<String>()
        .toList(growable: false);
  }
}

@immutable
class ModifierGroupDto {
  const ModifierGroupDto({
    required this.id,
    required this.name,
    required this.required,
    required this.minSelect,
    required this.maxSelect,
    required this.modifiers,
  });

  factory ModifierGroupDto.fromJson(Map<String, dynamic> json) {
    return ModifierGroupDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      required: json['required'] as bool? ?? false,
      minSelect: json['min_select'] as int? ?? 0,
      maxSelect: json['max_select'] as int? ?? 1,
      modifiers: ((json['modifiers'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ModifierDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String name;

  // ignore: avoid_field_initializers_in_const_classes
  final bool required;
  final int minSelect;
  final int maxSelect;
  final List<ModifierDto> modifiers;

  /// The least a customer may choose here. A group flagged required needs one
  /// even when its stated minimum is zero - the same rule the backend applies.
  int get effectiveMinimum => required ? (minSelect < 1 ? 1 : minSelect) : minSelect;

  bool get allowsMultiple => maxSelect == 0 || maxSelect > 1;
}

@immutable
class ModifierDto {
  const ModifierDto({required this.id, required this.name, required this.priceDeltaCentimes});

  factory ModifierDto.fromJson(Map<String, dynamic> json) {
    return ModifierDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      priceDeltaCentimes: json['price_delta_centimes'] as int? ?? 0,
    );
  }

  final String id;
  final String name;
  final int priceDeltaCentimes;
}

/// A dish found by the server's search (audit CA-32), in a branch that can
/// reach the customer - whether or not its menu was opened on this phone.
class SearchDish {
  const SearchDish({
    required this.id,
    required this.name,
    required this.priceCentimes,
    required this.branchId,
    this.allergens = const [],
    this.dietary = const [],
    this.markCodes = const [],
  });

  factory SearchDish.fromJson(Map<String, dynamic> json) => SearchDish(
        id: json['id'] as String? ?? '',
        name: json['name'] as String? ?? '',
        priceCentimes: json['price_centimes'] as int? ?? 0,
        branchId: json['branch_id'] as String? ?? '',
        allergens: MenuItemDto._labels(json['allergens']),
        dietary: MenuItemDto._labels(json['dietary']),
        markCodes: [...MenuItemDto._codes(json['allergens']), ...MenuItemDto._codes(json['dietary'])],
      );

  final String id;
  final String name;
  final int priceCentimes;
  final String branchId;

  /// Allergens and dietary marks in the customer's language, as on the menu
  /// (QA Q1). A dish found only by the server used to come without them, so
  /// "Fits my diet" let a Cheese Burger through a Milk allergy.
  final List<String> allergens;
  final List<String> dietary;

  /// The same as codes, for [DietaryPreferences.fits].
  final List<String> markCodes;
}


/// A restaurant's ratings for its Reviews tab (HungerStation plan R6): the
/// average, how many, and the newest written comments.
@immutable
class RestaurantRatings {
  const RestaurantRatings({required this.average, required this.count, this.comments = const []});

  factory RestaurantRatings.fromJson(Map<String, dynamic> json) => RestaurantRatings(
        average: (json['average'] as num?)?.toDouble(),
        count: (json['count'] as num?)?.toInt() ?? 0,
        comments: ((json['comments'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => RestaurantReview.fromJson(e.cast<String, dynamic>()))
            .whereType<RestaurantReview>()
            .toList(growable: false),
      );

  /// Null when nobody has rated.
  final double? average;
  final int count;
  final List<RestaurantReview> comments;
}

/// One customer's written review: "Amani K.", the stars, the words, the day.
@immutable
class RestaurantReview {
  const RestaurantReview({required this.comment, this.author, this.score, this.createdAt});

  /// Null for one with no words: there would be nothing to read.
  static RestaurantReview? fromJson(Map<String, dynamic> json) {
    final comment = json['comment'];
    if (comment is! String || comment.trim().isEmpty) return null;
    final author = json['author'];
    final score = (json['score'] as num?)?.toInt();
    return RestaurantReview(
      comment: comment.trim(),
      author: author is String && author.trim().isNotEmpty ? author.trim() : null,
      score: score != null && score >= 1 && score <= 5 ? score : null,
      createdAt: DateTime.tryParse(json['created_at'] as String? ?? ''),
    );
  }

  final String comment;

  /// A first name and an initial, or null when the customer gave none.
  final String? author;

  /// 1 to 5, or null when the API did not say.
  final int? score;
  final DateTime? createdAt;
}
