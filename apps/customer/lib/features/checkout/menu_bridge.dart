import '../../domain/models/catalogue_models.dart';

/// Joining the app's bundled storefronts to the backend's records.
///
/// The app ships photography and logos for four restaurants and identifies
/// them by its own ids; the backend identifies the same four by slug. They
/// agree on three of the four and disagree on one - `shawarmaman` here,
/// `shawarmama` there - which is exactly why this is a table and not a string
/// comparison. A display name would be worse still: it gets renamed, re-cased
/// and translated, and the artwork would vanish the day somebody fixed an
/// apostrophe.
class MenuBridge {
  const MenuBridge._();

  /// backend slug -> the id the app's catalogue and artwork use.
  static const Map<String, String> _slugToLocalId = {
    'burger-lab': 'burger-lab',
    'shawarmama': 'shawarmaman',
    'nice-cream': 'nice-cream',
    'chocolate-sarayi': 'chocolate-sarayi',
  };

  static String localIdFor(String backendSlug) => _slugToLocalId[backendSlug] ?? backendSlug;

  static String? backendSlugFor(String localId) {
    for (final entry in _slugToLocalId.entries) {
      if (entry.value == localId) return entry.key;
    }

    return null;
  }

  /// Find the branch of [localRestaurantId] that can reach the chosen point.
  ///
  /// Null when nothing in the serviceable list matches - which is the honest
  /// answer when a customer built a cart and then moved to an address that
  /// restaurant does not deliver to.
  static ServiceableRestaurant? branchFor(
    String localRestaurantId,
    List<ServiceableRestaurant> serviceable,
  ) {
    final slug = backendSlugFor(localRestaurantId);

    for (final restaurant in serviceable) {
      if (restaurant.slug == slug) return restaurant;
      // A backend that adds a fifth restaurant the app has no table entry for
      // still matches on its own slug.
      if (restaurant.slug == localRestaurantId) return restaurant;
    }

    return null;
  }

  /// Match a cart line to the backend item it stands for.
  ///
  /// By name, within one branch's menu. That is a narrow join - the seeder
  /// carries the app's catalogue item for item - and it is checked rather than
  /// assumed: an unmatched line stops the order instead of being dropped, so
  /// nobody is charged for a basket that quietly lost something.
  static MenuItemDto? itemFor(String name, BranchMenu menu) {
    final wanted = _normalise(name);

    for (final item in menu.allItems) {
      if (_normalise(item.name) == wanted) return item;
    }

    return null;
  }

  /// Match a chosen option to the backend modifier on that item.
  static ModifierDto? modifierFor(String name, MenuItemDto item) {
    final wanted = _normalise(name);

    for (final group in item.modifierGroups) {
      for (final modifier in group.modifiers) {
        if (_normalise(modifier.name) == wanted) return modifier;
      }
    }

    return null;
  }

  /// Case and spacing differ between a menu row and a cart line; an accent
  /// does not, because "Crêpe" and "Crepe" are different words to a kitchen.
  static String _normalise(String value) =>
      value.trim().toLowerCase().replaceAll(RegExp(r'\s+'), ' ');
}
