import 'dart:async';

import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../domain/repositories/customer_repositories.dart';
import '../features/session/customer_session.dart';
import 'cart_controller.dart';
import 'favourites_store.dart';
import '../l10n/tr.dart';

/// Format an integer Franc amount with thin-space thousands separators, e.g.
/// `45800` → `45 800 FC`. [signed] prefixes a `+` for positive values.
String formatFc(int fc, {bool signed = false}) {
  final neg = fc < 0;
  final digits = fc.abs().toString();
  final buf = StringBuffer();
  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buf.write(' ');
    buf.write(digits[i]);
  }
  final sign = neg ? '−' : (signed ? '+' : '');
  return '$sign${buf.toString()} FC';
}

/// An amount in minor units in its own currency (audit G-40): francs as
/// [formatFc] shows them, dollars with their cents. Never converted here.
String formatMoney(int minor, String currency) {
  if (currency != 'USD') return formatFc(minor ~/ 100);

  final neg = minor < 0;
  final whole = formatFc(minor.abs() ~/ 100).replaceAll(' FC', '');
  final cents = (minor.abs() % 100).toString().padLeft(2, '0');
  return '${neg ? '−' : ''}\$$whole.$cents';
}

/// The three launch languages for the Kinshasa / Brazzaville market.
enum AppLanguage { francais, english, lingala, swahili, tshiluba }

extension AppLanguageX on AppLanguage {
  String get label => switch (this) {
        AppLanguage.francais => 'Français',
        AppLanguage.english => 'English',
        AppLanguage.lingala => 'Lingála',
        AppLanguage.swahili => 'Kiswahili',
        AppLanguage.tshiluba => 'Tshiluba',
      };

  String get nativeSubtitle => switch (this) {
        AppLanguage.francais => tr('French'),
        AppLanguage.english => tr('English'),
        AppLanguage.lingala => tr('Lingala'),
        AppLanguage.swahili => tr('Swahili'),
        AppLanguage.tshiluba => tr('Tshiluba'),
      };

  String get flag => switch (this) {
        AppLanguage.francais => '🇫🇷',
        AppLanguage.english => '🇬🇧',
        AppLanguage.lingala || AppLanguage.swahili || AppLanguage.tshiluba => '🇨🇩',
      };

  /// What [tr] and the API's Accept-Language header use.
  String get code => switch (this) {
        AppLanguage.francais => 'fr',
        AppLanguage.english => 'en',
        AppLanguage.lingala => 'ln',
        AppLanguage.swahili => 'sw',
        AppLanguage.tshiluba => 'lua',
      };

  static AppLanguage? fromCode(String? code) =>
      AppLanguage.values.where((l) => l.code == code).firstOrNull;

  /// Whether Lingala is offered (staging QA R6 hid it while its file was a
  /// few words). Its file is now complete; set to false to hide it again.
  static bool lingalaReady = true;

  /// The same switch for Swahili and Tshiluba (the five languages of the
  /// app: English, French, Lingala, Swahili, Tshiluba).
  static bool swahiliReady = true;
  static bool tshilubaReady = true;

  /// The languages the customer can choose, in order.
  static List<AppLanguage> get offered => [
        for (final l in AppLanguage.values)
          if (switch (l) {
            AppLanguage.lingala => lingalaReady,
            AppLanguage.swahili => swahiliReady,
            AppLanguage.tshiluba => tshilubaReady,
            _ => true,
          })
            l,
      ];

  /// [fromCode], for a language that is offered: a phone or a saved choice
  /// in Lingala, while it is hidden, gets French, which is what it mostly
  /// showed anyway.
  static AppLanguage? offeredFromCode(String? code) {
    final language = fromCode(code);
    if (language == null || offered.contains(language)) return language;
    return AppLanguage.francais;
  }
}

/// How the restaurant list is presented. The customer picks; the choice
/// sticks for the session.
enum RestaurantListLayout {
  /// Big photo per restaurant, details beneath it.
  card,

  /// One compact row per restaurant — more of them on screen at once.
  list,
}

/// One delivery address the customer has saved.
///
/// Identified by [id], never by [label]: two addresses may both be called
/// "Other", and a label can be renamed without the selection jumping.
@immutable
class SavedAddress {
  const SavedAddress({
    required this.id,
    required this.label,
    required this.line,
    this.isDefault = false,
  });

  final String id;

  /// Short name shown in the header — "Home", "Work", or anything typed.
  final String label;

  /// The street line shown under the label and used on the receipt.
  final String line;

  /// The account's default: the one chosen when the customer signs in.
  final bool isDefault;
}

/// Process-wide profile + preferences + wallet state. Plain [ChangeNotifier]
/// singleton, matching the pattern used by `CartController`, so screens can
/// rebuild via [ListenableBuilder] without a state-management dependency.
///
/// There is no wallet: the API has none, so a balance here would be invented
/// money.
class AppState extends ChangeNotifier {
  AppState._();
  static final AppState instance = AppState._();

  // ─── Session ─────────────────────────────────────────────────────────
  // Identity, addresses and rewards belong to the backend session, not to
  // this class. Attached once at launch; until then, and for every guest,
  // there is no customer here at all.
  //
  // The distinction is the whole point of guest mode. A demo profile with a
  // name and a "Gold Member" tier, shown to somebody who has never signed in,
  // is not a placeholder - it is a claim about an account they do not have.
  CustomerSession? _session;

  void attachSession(CustomerSession session) {
    if (identical(_session, session)) return;

    _session?.removeListener(_onSessionChanged);
    _session = session..addListener(_onSessionChanged);
    _wasAuthenticated = session.isAuthenticated;

    // Favourites go to the account while signed in (audit G-103).
    CartController.instance.onFavoriteChanged = (id, favourite) {
      if (session.isAuthenticated) {
        unawaited(session.setFavourite(id, favourite: favourite));
      }
    };

    /*
     * Announced after the current frame, not during it.
     *
     * This is called from initState, which runs inside build - and telling a
     * widget that is currently building that it needs to build again throws.
     * The microtask runs once the frame is done, when marking listeners dirty
     * is legal again.
     */
    scheduleMicrotask(notifyListeners);
  }

  CustomerSession? get session => _session;

  bool _wasAuthenticated = false;

  /*
   * Signing out, or the session ending, forgets everything this phone kept
   * about that person (audit CA-09): the name, email and phone edited here,
   * the photo, favourites and recent searches. The next person to use the
   * phone - or the same phone signed into another account - starts clean.
   */
  Future<void> _loadFavourites() async {
    final session = _session;
    // What was favourited as a guest joins the account (TL-048), rather than
    // being replaced by it.
    final asGuest = CartController.instance.favoriteIds;
    final result = await session?.favourites();
    final ids = result?.valueOrNull;
    if (ids == null || session == null) return;
    final added = asGuest.where((id) => !ids.contains(id)).toList();
    for (final id in added) {
      unawaited(session.setFavourite(id, favourite: true));
    }
    CartController.instance.replaceFavorites([...ids, ...added]);
    unawaited(GuestFavouritesStore().clear());
  }

  void _onSessionChanged() {
    final now = isAuthenticated;
    if (!_wasAuthenticated && now) {
      unawaited(_loadFavourites());
    }
    if (_wasAuthenticated && !now) {
      _avatarFilePath = null;
      CartController.instance.forgetPerson();
    }
    _wasAuthenticated = now;
    notifyListeners();
  }

  bool get isAuthenticated => _session?.isAuthenticated ?? false;

  // ─── Profile ────────────────────────────────────────────────────────
  /// The signed-in customer's name, or empty for a guest.
  String get name => _session?.profile?.name ?? '';

  String get email => _session?.profile?.email ?? '';

  String get phone => _session?.profile?.phone ?? '';

  /// Null for a guest. Screens show "Sign in to earn points" rather than a
  /// tier nobody was awarded.
  ///
  /// One name everywhere (TL-039): the tier the loyalty API gives, the same
  /// one Rewards shows, or nothing until it has been read.
  String? get memberTier {
    if (!isAuthenticated) return null;
    final tier = _session?.loyaltyBalance?.tierName;
    return tier == null || tier.isEmpty ? null : tr('{tier} member', {'tier': tier});
  }

  /// Local file path of a photo the customer picked (image_picker).
  String? _avatarFilePath;

  String? get avatarFilePath => _avatarFilePath;

  /// Back to initials.
  void clearAvatar() {
    _avatarFilePath = null;
    notifyListeners();
  }

  /// Up to two letters from the customer's name, for the profile picture.
  /// Empty for a guest.
  String get initials {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty);
    return parts.take(2).map((p) => p.characters.first.toUpperCase()).join();
  }

  /// First name only, for greetings. Empty for a guest, so a header can fall
  /// back to "Welcome" instead of greeting nobody by name.
  String get firstName => _session?.profile?.greetingName ?? '';

  void setAvatarFile(String path) {
    _avatarFilePath = path;
    notifyListeners();
  }

  /// Save the name and email on the account (audit CA-28).
  ///
  /// These used to change only what this phone displayed. Returns the
  /// reason it failed, or null when saved. A guest has no account to save to.
  Future<String?> updateProfile({required String name, String? email}) async {
    final session = _session;
    if (!isAuthenticated || session == null) return tr('Sign in to save your details.');

    final parts = name.trim().split(RegExp(r'\s+'));
    final failure = await session.updateProfile(
      firstName: parts.first,
      lastName: parts.skip(1).join(' '),
      email: email,
    );
    return failure?.message;
  }

  // ─── Browsing preferences ────────────────────────────────────────────
  /// Defaults to the compact list: more restaurants visible per screen.
  RestaurantListLayout _restaurantLayout = RestaurantListLayout.list;
  RestaurantListLayout get restaurantLayout => _restaurantLayout;

  void setRestaurantLayout(RestaurantListLayout layout) {
    if (_restaurantLayout == layout) return;
    _restaurantLayout = layout;
    notifyListeners();
  }

  // ─── Delivery addresses ──────────────────────────────────────────────
  // Read from the session. A guest has none - not a seeded "Home" and "Work"
  // belonging to nobody - and the header shows an invitation to choose a
  // location instead of an address the customer never entered.

  List<SavedAddress> get addresses => List.unmodifiable(
        (_session?.addresses ?? const []).map(
          (a) => SavedAddress(id: a.id, label: addressLabelText(a.label), line: a.address, isDefault: a.isDefault),
        ),
      );

  /// The point orders are delivered to, or null when nothing is chosen.
  DeliveryPoint? get deliveryPoint => _session?.deliveryPoint;

  bool get hasDeliveryPoint => deliveryPoint != null;

  String? get selectedAddressId => deliveryPoint?.addressId;

  SavedAddress? get selectedAddress {
    final point = deliveryPoint;
    if (point == null) return null;

    return SavedAddress(
      id: point.addressId ?? 'temporary',
      label: addressLabel,
      line: point.line,
    );
  }

  /// What the header shows. "Choose delivery location" is not a placeholder
  /// address - it is the action the customer still has to take.
  String get addressLabel {
    final point = deliveryPoint;
    if (point == null) return tr('Choose delivery location');
    // A saved address carries the server's Home / Work / Other; shown in the
    // customer's language (audit CA-33).
    return point.isSaved ? addressLabelText(point.label) : point.label;
  }

  String get addressLine => deliveryPoint?.line ?? '';

  /// Deliver to [id]. Ignores an unknown id rather than blanking the header.
  void selectAddress(String id) {
    _session?.selectAddress(id);
  }

  /// Save a new address against the account.
  ///
  /// Coordinates are required, because the backend decides coverage, dispatch
  /// and tracking from them - a street line alone finds nobody. When the
  /// customer has not given us a point yet, this refuses rather than saving an
  /// address at a guessed location.
  Future<bool> addAddress({
    required String label,
    required String line,
    double? lat,
    double? lng,
    String? instructions,
  }) async {
    final session = _session;
    if (session == null || !session.isAuthenticated) return false;

    // Without coordinates given, only a position the customer chose (the
    // phone's location or a pin) stands in; never the test location or a
    // point the app picked (staging QA R2, P6).
    final point = session.deliveryPoint;
    final usable = point != null && point.isLocatedOrPinned ? point : null;
    final latitude = lat ?? usable?.lat;
    final longitude = lng ?? usable?.lng;

    if (latitude == null || longitude == null) return false;

    final result = await session.addAddress(
      AddressDraft(
        address: line,
        lat: latitude,
        lng: longitude,
        label: label,
        instructions: instructions == null || instructions.trim().isEmpty ? null : instructions.trim(),
      ),
    );

    return result.isSuccess;
  }

  /// Change a saved address. Returns false when there is no account to change
  /// it on.
  Future<bool> updateAddress(
    String id, {
    String? label,
    String? line,
    double? lat,
    double? lng,
    String? instructions,
  }) async {
    final session = _session;
    if (session == null || !session.isAuthenticated) return false;

    // New coordinates when the customer moved the address (audit CA-02); an
    // edit used to change the text and keep the old position.
    final result = await session.updateAddress(
      id,
      address: line,
      label: label,
      lat: lat,
      lng: lng,
      instructions: instructions,
    );

    return result.isSuccess;
  }

  /// Delete a saved address. The last one is kept: an order has to go
  /// somewhere, and a guest has none to delete.
  Future<bool> deleteAddress(String id) async {
    final session = _session;
    if (session == null || !session.isAuthenticated || session.addresses.length <= 1) return false;

    return await session.deleteAddress(id) == null;
  }

  /// Make [id] the account's default address (audit CA-28).
  Future<bool> makeDefaultAddress(String id) async {
    final session = _session;
    if (session == null || !session.isAuthenticated) return false;

    return await session.makeDefaultAddress(id) == null;
  }

  // ─── Preferences ────────────────────────────────────────────────────
  AppLanguage _language = AppLanguage.francais;
  ThemeMode _themeMode = ThemeMode.system;

  AppLanguage get language => _language;
  ThemeMode get themeMode => _themeMode;

  String get themeModeLabel => switch (_themeMode) {
        ThemeMode.system => tr('System'),
        ThemeMode.light => tr('Light'),
        ThemeMode.dark => tr('Dark'),
      };

  /// Changes every screen's language, and the server's, and remembers it.
  void setLanguage(AppLanguage l) {
    _language = l;
    AppLocale.languageCode = l.code;
    notifyListeners();
    unawaited(_writeLanguage(l));
  }

  static const _languageKey = 'tastylife.language';

  /// Reads the saved choice. Called once at launch, before the first frame,
  /// so a customer who chose English never sees French flash first.
  Future<void> restoreLanguage({
    SharedPreferencesAsync? prefs,
    List<Locale>? phoneLocales,
  }) async {
    try {
      final store = prefs ?? SharedPreferencesAsync();
      // The theme choice is kept with the language (audit NF-098); it used to
      // reset to the default on every launch.
      final savedTheme = await store.getString(_themeKey);
      final themeMatch = ThemeMode.values.where((m) => m.name == savedTheme).firstOrNull;
      if (themeMatch != null) _themeMode = themeMatch;
      final saved = await store.getString(_languageKey);
      // Nothing chosen yet: the phone's own languages, in its order (audit
      // G-51). The app used to start in French whatever the phone said.
      final language = AppLanguageX.offeredFromCode(saved) ??
          languageFromPhone(phoneLocales ?? WidgetsBinding.instance.platformDispatcher.locales);
      if (language == null) return;
      _language = language;
      AppLocale.languageCode = language.code;
      notifyListeners();
    } catch (e) {
      // No preference store (a widget test, an unsupported platform): French.
      debugPrint('Language preference unreadable, using French: $e');
    }
  }

  /// The first of the phone's languages the app has, or null.
  static AppLanguage? languageFromPhone(List<Locale> phone) {
    for (final locale in phone) {
      final match = AppLanguageX.offeredFromCode(locale.languageCode);
      if (match != null) return match;
    }
    return null;
  }

  Future<void> _writeLanguage(AppLanguage l) async {
    try {
      await SharedPreferencesAsync().setString(_languageKey, l.code);
    } catch (e) {
      debugPrint('Language preference not saved: $e');
    }
  }

  static const _themeKey = 'tastylife.theme';

  void setThemeMode(ThemeMode m) {
    _themeMode = m;
    notifyListeners();
    unawaited(() async {
      try {
        await SharedPreferencesAsync().setString(_themeKey, m.name);
      } catch (e) {
        debugPrint('Theme preference not saved: $e');
      }
    }());
  }
}
