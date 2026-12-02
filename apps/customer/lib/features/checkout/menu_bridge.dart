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
}
