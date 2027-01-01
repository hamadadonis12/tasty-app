import '../../domain/models/browse_models.dart';
import '../../domain/models/catalogue_models.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../checkout/menu_bridge.dart';
import '../../l10n/tr.dart';
import '../../domain/models/branch_status.dart';
import 'branch_state_label.dart';

/// Backend records, in the shape the screens already render.
///
/// The screens keep their models; what changes is where the contents come
/// from. Identity, price, availability, menu text and ordering are the
/// backend's - so a cart built on these carries UUIDs the database recognises
/// rather than names that happen to match today.
///
/// Cuisines, tags, district and ratings come from the backend too (audit
/// G-111); the demo storefronts' made-up values are no longer used. What is
/// still local is the bundled logo, looked up by a stable key rather than by
/// a display name. A dish photo is the restaurant's own or none (tracker
/// RM-39). The cover photo is the restaurant's own too; without one, the
/// owner asked for a food photo matching its cuisine rather than the plain
/// brand colour (see RestaurantCover).
class CatalogueAssembler {
  const CatalogueAssembler._();

  /// Build a storefront from a serviceable branch, with its menu if loaded.
  ///
  /// [deals] are the restaurant's own offers from the list for the place;
  /// the menu's own, read on every request, win once it is loaded.
  static Restaurant restaurant(ServiceableRestaurant source, {BranchMenu? menu, List<RestaurantDeal>? deals}) {
    final assetKey = MenuBridge.localIdFor(source.slug);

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
      // The menu's state is worked out on every request, so it is the
      // fresher of the two once a menu has been read.
      branchStatus: _status(source, menu),

      // What the restaurant chose from TastyLife's lists, in the customer's
      // language (audit G-111).
      cuisine: source.cuisines.map((c) => c.name).join(', '),
      // The branch's district when the restaurant set one; its name otherwise.
      district: source.district ?? source.branchName,
      // The restaurant's own cover photo (owner request, like HungerStation),
      // or none: screens then show a food photo for its cuisine with its
      // logo on top (see RestaurantCover).
      heroImage: source.coverUrl ?? '',
      coverUrl: source.coverUrl,
      coverSizes: source.coverSizes,
      logoUrl: source.logoUrl,
      closedLook: source.closedLook,
      busyLook: source.busyLook,
      cuisineCodes: [for (final c in source.cuisines) c.code.toLowerCase()],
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
      // The fee to the chosen address and the minimum, worked out by the
      // server from the same rules as checkout (HungerStation plan F3);
      // never guessed.
      deliveryFeeCentimes: source.deliveryFeeCentimes,
      freeDelivery: source.freeDelivery,
      freeDeliveryOverCentimes: source.freeDeliveryOverCentimes,
      minimumOrderCentimes: source.minimumOrderCentimes ?? menu?.minimumOrderCentimes,
      smallOrderThresholdCentimes: source.smallOrderThresholdCentimes,
      smallOrderFeeCentimes: source.smallOrderFeeCentimes,
      popularItemIds: menu?.popularItemIds ?? const [],
      // The menu's are worked out when it was read, so fresher (plan F4).
      offers: menu?.offers ?? source.offers,
      deals: menu?.deals ?? deals ?? const [],

      menu: menu == null ? const [] : items(menu, assetKey),
    );
  }

  static BranchStatus _status(ServiceableRestaurant source, BranchMenu? menu) {
    final fromMenu = menu?.status;
    if (fromMenu == null) return source.status;
    // A menu from an API that sends only the busy flag knows nothing about
    // opening hours: the list's closed state stands.
    if (fromMenu.state == BranchState.busy && !source.status.canOrder) return source.status;
    return fromMenu;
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
      // The restaurant's own photo (audit CA-22), or none: a dish without one
      // shows the restaurant's logo on the brand colour, not a bundled photo
      // of somebody else's food (RM-39).
      image: (item.imageUrl != null && item.imageUrl!.startsWith('https://')) ? item.imageUrl! : '',
      available: item.available,
      availableFrom: item.available ? null : item.availableFrom,
      availabilityNote: item.available ? null : _availabilityNote(item),
      category: categoryName,
      allergens: item.allergens,
      dietary: item.dietary,
      markCodes: item.markCodes,
      gallery: item.photoUrls,
      servingNote: servingNote(item.servingTimes),
      // No badge: "#1 THIS MONTH" and "HOUSE FAVOURITE" were claims about
      // sales nobody had measured (audit N-08).
      modifiers: item.modifierGroups.map(_group).toList(growable: false),
      orderCount: item.orderCount,
      wasPrice: item.compareAtCentimes == null ? null : item.compareAtCentimes! / 100,
      oftenWith: item.oftenWith,
      quickChoices: [
        for (final c in item.quickChoices) (modifierIds: c.modifierIds, orderCount: c.orderCount),
      ],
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

  /// "Available from 07:00", for a dish that is in stock but not served at
  /// this hour (customer app audit P0 item 3): it is not sold out.
  static String availableFromNote(DateTime at, {DateTime? now}) {
    final today = now ?? DateTime.now();
    final time = BranchStateText.hhmm(at);
    if (BranchStatus.isSameDay(at, today)) return tr('Available from {time}', {'time': time});
    if (BranchStatus.isSameDay(at, today.add(const Duration(days: 1)))) {
      return tr('Available tomorrow from {time}', {'time': time});
    }
    final local = at.toLocal();
    return tr('Available {day} from {time}', {
      'day': '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}',
      'time': time,
    });
  }

  static String _availabilityNote(MenuItemDto item) {
    final from = item.availableFrom;
    if (from != null) return availableFromNote(from);
    return switch (item.availability) {
      'out_of_stock_until_open' => tr('Sold out until the restaurant next opens'),
      _ => tr('Not available right now'),
    };
  }
}
