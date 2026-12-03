import '../../domain/models/catalogue_models.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../widgets/tasty_food_image.dart';
import '../checkout/menu_bridge.dart';
import '../../l10n/tr.dart';

/// Backend records, in the shape the screens already render.
///
/// The screens keep their models; what changes is where the contents come
/// from. Identity, price, availability, menu text and ordering are the
/// backend's - so a cart built on these carries UUIDs the database recognises
/// rather than names that happen to match today.
///
/// Cuisines, tags, district and ratings come from the backend too (audit
/// G-111); the demo storefronts' made-up values are no longer used. What is
/// still local is presentation only - the bundled photography and the logo -
/// looked up by a stable key rather than by a display name.
class CatalogueAssembler {
  const CatalogueAssembler._();

  /// Build a storefront from a serviceable branch, with its menu if loaded.
  static Restaurant restaurant(ServiceableRestaurant source, {BranchMenu? menu}) {
    final assetKey = MenuBridge.localIdFor(source.slug);
    final local = _localRestaurant(assetKey);

    return Restaurant(
      // The backend's restaurant id. Everything that reaches the database uses
      // branchId; this identifies the storefront.
      id: source.id,
      assetKey: assetKey,
      branchId: source.branchId,
      branchName: source.branchName,
      name: source.name,
      isOpen: source.isOpen,
      orderable: source.orderable,
      promoted: source.promoted,

      // What the restaurant chose from TastyLife's lists, in the customer's
      // language (audit G-111).
      cuisine: source.cuisines.map((c) => c.name).join(', '),
      // The branch's district when the restaurant set one; its name otherwise.
      district: source.district ?? source.branchName,
      heroImage: local?.heroImage ?? '',
      // Customers' own ratings. Zero (no stars shown) until somebody rates.
      rating: source.ratingAverage ?? 0.0,
      reviewCount: source.ratingCount,
      // Lower-case codes and names, for the category and search filters.
      tags: [
        for (final entry in [...source.cuisines, ...source.tags]) ...[
          entry.code.toLowerCase(),
          entry.name.toLowerCase(),
        ],
      ],
      currency: source.currency,
      combos: menu?.combos ?? const [],
      // No price tier: the API has none, and the bundled "$" / "$$" marks
      // read as US dollars in a franc market.
      priceLevel: '',

      // The backend's estimate, or none (audit N-08): the bundled catalogue's
      // minutes were made up. The delivery fee is quoted at checkout and
      // deliberately not guessed here either.
      etaMinutes: source.etaMinutes ?? 0,
      deliveryFee: 0,

      menu: menu == null ? const [] : items(menu, assetKey),
    );
  }

  /// Build the menu for one branch.
  static List<MenuItem> items(BranchMenu menu, String restaurantAssetKey) {
    final result = <MenuItem>[];

    for (final category in menu.categories) {
      for (final item in category.items) {
        result.add(menuItem(item, category.name, restaurantAssetKey));
      }
    }

    return result;
  }

  /// "Mon, Tue 07:00–11:00", or null for a dish served whenever the branch is
  /// open (audit G-125).
  static String? servingNote(List<ServingTime> times) {
    if (times.isEmpty) return null;

    final days = [tr('Mon'), tr('Tue'), tr('Wed'), tr('Thu'), tr('Fri'), tr('Sat'), tr('Sun')];
    final byRange = <String, List<int>>{};
    for (final t in times) {
      byRange.putIfAbsent('${t.startsAt}–${t.endsAt}', () => <int>[]).add(t.weekday);
    }

    return byRange.entries.map((e) {
      final list = (e.value.toSet().toList()..sort()).where((d) => d >= 0 && d < 7).map((d) => days[d]);
      return '${list.join(', ')} ${e.key}';
    }).join(' · ');
  }

  static MenuItem menuItem(MenuItemDto item, String categoryName, String restaurantAssetKey) {
    final local = _localItem(item.assetKey, restaurantAssetKey);

    return MenuItem(
      // The backend's UUID. This is what the cart carries and what an order
      // is placed against.
      id: item.id,
      assetKey: item.assetKey,
      name: item.name,
      // The restaurant's own words only (audit N-08). The bundled catalogue's
      // descriptions were written for a demo, not by the kitchen.
      description: item.description ?? '',
      priceCentimes: item.priceCentimes,
      // Shown while browsing; the server prices the order.
      price: item.priceCentimes / 100,
      // The restaurant's own photo first (audit CA-22); it was read from the
      // server and then ignored. Bundled photos only fill in where none was
      // uploaded.
      image: (item.imageUrl != null && item.imageUrl!.startsWith('https://'))
          ? item.imageUrl!
          : TastyFoodAssets.forAssetKey(item.assetKey) ?? local?.image ?? '',
      available: item.available,
      availabilityNote: item.available ? null : _availabilityNote(item),
      category: categoryName,
      allergens: item.allergens,
      dietary: item.dietary,
      gallery: item.photoUrls,
      servingNote: servingNote(item.servingTimes),
      // No badge: "#1 THIS MONTH" and "HOUSE FAVOURITE" were claims about
      // sales nobody had measured (audit N-08).
      modifiers: item.modifierGroups.map(_group).toList(growable: false),
    );
  }

  static ModifierGroup _group(ModifierGroupDto group) {
    return ModifierGroup(
      id: group.id,
      name: group.name,
      required: group.required,
      minSelect: group.effectiveMinimum,
      // A group that takes more than one is rendered as checkboxes.
      multiSelect: group.allowsMultiple,
      maxSelect: group.maxSelect == 0 ? null : group.maxSelect,
      options: group.modifiers
          .map(
            (m) => ModifierOption(
              id: m.id,
              name: m.name,
              priceDelta: m.priceDeltaCentimes / 100,
            ),
          )
          .toList(growable: false),
    );
  }

  static String _availabilityNote(MenuItemDto item) {
    return switch (item.availability) {
      'out_of_stock_until_open' => tr('Sold out until the restaurant next opens'),
      _ => tr('Not available right now'),
    };
  }

  /// The bundled storefront this backend record corresponds to, for its
  /// photography and the demo metadata beside it.
  static Restaurant? _localRestaurant(String assetKey) {
    for (final candidate in RestaurantCatalog.all) {
      if (candidate.id == assetKey) return candidate;
    }

    return null;
  }

  /// The bundled item, matched on the backend's asset key.
  ///
  /// The local catalogue happens to use those same strings as its own ids,
  /// which is why this is a lookup and not a name comparison.
  static MenuItem? _localItem(String? assetKey, String restaurantAssetKey) {
    if (assetKey == null) return null;

    final restaurant = _localRestaurant(restaurantAssetKey);

    for (final candidate in restaurant?.menu ?? const <MenuItem>[]) {
      if (candidate.id == assetKey) return candidate;
    }

    return null;
  }
}
