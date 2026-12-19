import 'package:flutter/foundation.dart';

@immutable
class ModifierOption {
  const ModifierOption({required this.name, this.priceDelta = 0, this.id});

  /// The backend's identifier for this option.
  ///
  /// What actually travels in an order. The name beside it is for the person
  /// reading the screen: it gets edited and translated, and an order built
  /// from names would start serving different food the day a kitchen renamed
  /// "Extra cheese" to "Supplément fromage".
  ///
  /// Null only for a locally defined option that was never on a backend menu -
  /// the developer gallery, and nothing a customer reaches.
  final String? id;

  final String name;

  /// For display only. What the customer is charged comes back from the server
  /// when the cart is priced.
  final double priceDelta;
}

@immutable
class ModifierGroup {
  const ModifierGroup({
    required this.name,
    required this.options,
    this.required = false,
    this.multiSelect = false,
    this.maxSelect,
    this.minSelect = 0,
    this.id,
  });

  /// The backend's identifier for this group, when it came from one.
  final String? id;

  final String name;

  /// The least the customer may choose. A group flagged [required] needs one
  /// even when this is zero - the same rule the backend enforces.
  final int minSelect;
  final List<ModifierOption> options;

  /// Single-select groups (radios) with [required] true always keep one option
  /// chosen. Ignored for [multiSelect] groups.
  final bool required;

  /// When true the group renders as checkboxes — the customer can pick zero or
  /// more add-ons, each adding its [ModifierOption.priceDelta] to the total.
  final bool multiSelect;

  /// Optional cap on how many options a [multiSelect] group accepts. Null = no
  /// limit. Once the cap is hit, unchecked options disable.
  final int? maxSelect;
}

@immutable
class MenuItem {
  const MenuItem({
    required this.id,
    required this.name,
    required this.description,
    required this.price,
    required this.image,
    this.badge,
    this.featured = false,
    this.modifiers = const [],
    this.category = 'Menu',
    this.assetKey,
    this.priceCentimes,
    this.available = true,
    this.availabilityNote,
    this.allergens = const [],
    this.dietary = const [],
    this.markCodes = const [],
    this.gallery = const [],
    this.servingNote,
    this.availableFrom,
    this.orderCount,
    this.quickChoices = const [],
    this.wasPrice,
    this.oftenWith = const [],
  });

  /// Ids of other dishes on this menu most often ordered with this one.
  final List<String> oftenWith;

  /// The price before a discount in francs, shown crossed out beside
  /// [price]. Null when there is no discount.
  final double? wasPrice;

  /// Whether a crossed-out price is worth showing.
  bool get hasWasPrice => wasPrice != null && wasPrice! > price;

  /// "1,000+ orders", from the server; null under 10.
  final int? orderCount;

  /// The option sets customers chose most for this dish, each a list of
  /// option ids with its own round order count.
  final List<({List<String> modifierIds, int? orderCount})> quickChoices;

  /// The backend's identifier, for anything that reaches the database.
  ///
  /// When this item was assembled from a backend menu this is its UUID, and it
  /// is what flows into the cart, the cart validation and the order. The local
  /// demo catalogue uses its own ids, which only ever reach the developer
  /// gallery.
  final String id;

  final String name;
  final String description;

  /// For display only; the server prices every order from its own rows.
  final double price;

  /// The server's price in centimes, when this item came from the backend.
  final int? priceCentimes;

  final String image;

  /// The stable handle the bundled photograph is looked up by.
  final String? assetKey;

  /// Whether the branch can sell it right now, as the backend decided.
  final bool available;

  /// Why not, in the backend's words, when it cannot be sold.
  final String? availabilityNote;

  /// In stock but not served at this hour: when it next is (customer app
  /// audit P0 item 3). Null when it is served now, or sold out.
  final DateTime? availableFrom;

  /// Cannot be sold and is not merely outside its serving hours: shown
  /// greyed with "Sold out", never with an add button.
  bool get soldOut => !available && availableFrom == null;
  final String? badge;
  final bool featured;
  final List<ModifierGroup> modifiers;

  /// Allergens and dietary marks, in the customer's language (audit G-125).
  final List<String> allergens;
  final List<String> dietary;

  /// Allergen and dietary marks as codes, for the customer's preferences
  /// (TL-005).
  final List<String> markCodes;

  /// The words for those of its allergens found in [avoid] (allergen codes),
  /// for a "Contains Milk" warning (QA Q1).
  ///
  /// [markCodes] starts with the allergen codes in the order of [allergens]
  /// (both read from the same list, see MenuItemDto.fromJson), so the two
  /// line up; a code past the end of [allergens] is a dietary mark.
  List<String> allergensIn(Set<String> avoid) {
    if (avoid.isEmpty) return const [];
    final out = <String>[];
    for (var i = 0; i < allergens.length && i < markCodes.length; i++) {
      if (avoid.contains(markCodes[i])) out.add(allergens[i]);
    }
    return out;
  }

  /// Photos of the dish beyond the cover.
  final List<String> gallery;

  /// When it is served, for a dish only sold at set times ("Mon–Fri
  /// 07:00–11:00"). Null when it is served whenever the branch is open.
  final String? servingNote;

  /// Section heading this item lives under on the restaurant page
  /// (e.g. "Signature Plates", "Drinks"). Items sharing a category group
  /// together under one labeled header.
  final String category;
}
