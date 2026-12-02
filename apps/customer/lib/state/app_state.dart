import 'dart:async';

import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../domain/repositories/customer_repositories.dart';
import '../features/session/customer_session.dart';
import 'cart_controller.dart';
import '../l10n/tr.dart';

/// 1 USD ≈ 2 700 CDF — mirrors [kUsdToCdf] in cart_controller. Kept local so
/// the wallet can format Franc amounts without importing the cart.
const double _usdToCdf = 2700.0;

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

/// The three launch languages for the Kinshasa / Brazzaville market.
enum AppLanguage { francais, english, lingala }

extension AppLanguageX on AppLanguage {
  String get label => switch (this) {
        AppLanguage.francais => 'Français',
        AppLanguage.english => 'English',
        AppLanguage.lingala => 'Lingála',
      };

  String get nativeSubtitle => switch (this) {
        AppLanguage.francais => tr('French'),
        AppLanguage.english => tr('English'),
        AppLanguage.lingala => tr('Lingala'),
      };

  String get flag => switch (this) {
        AppLanguage.francais => '🇫🇷',
        AppLanguage.english => '🇬🇧',
        AppLanguage.lingala => '🇨🇩',
      };

  /// What [tr] and the API's Accept-Language header use.
  String get code => switch (this) {
        AppLanguage.francais => 'fr',
        AppLanguage.english => 'en',
        AppLanguage.lingala => 'ln',
      };

  static AppLanguage? fromCode(String? code) =>
      AppLanguage.values.where((l) => l.code == code).firstOrNull;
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
  });

  final String id;

  /// Short name shown in the header — "Home", "Work", or anything typed.
  final String label;

  /// The street line shown under the label and used on the receipt.
  final String line;

  SavedAddress copyWith({String? label, String? line}) => SavedAddress(
    id: id,
    label: label ?? this.label,
    line: line ?? this.line,
  );
}

/// A saved payment method (mobile money, card, or cash).
class PaymentMethod {
  const PaymentMethod({required this.icon, required this.label, required this.sub});
  final IconData icon;
  final String label;
  final String sub;
}

/// A single wallet ledger entry. [amountFc] is signed: negative for spend,
/// positive for top-ups / refunds / bonuses.
class WalletTx {
  const WalletTx({
    required this.label,
    required this.amountFc,
    required this.sub,
    required this.icon,
  });
  final String label;
  final int amountFc;
  final String sub;
  final IconData icon;

  bool get positive => amountFc >= 0;
}

/// Process-wide profile + preferences + wallet state. Plain [ChangeNotifier]
/// singleton, matching the pattern used by `CartController`, so screens can
/// rebuild via [ListenableBuilder] without a state-management dependency.
///
/// This is what makes the formerly "coming soon" account & wallet actions
/// (edit profile, language, theme, send credit, add method, top up) real:
/// they mutate this shared state and every listening screen updates.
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
    final result = await _session?.favourites();
    final ids = result?.valueOrNull;
    if (ids != null) CartController.instance.replaceFavorites(ids);
  }

  void _onSessionChanged() {
    final now = isAuthenticated;
    if (!_wasAuthenticated && now) {
      unawaited(_loadFavourites());
    }
    if (_wasAuthenticated && !now) {
      _avatarFilePath = null;
      _avatarUrl = avatarChoices.first;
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
  String? get memberTier => isAuthenticated ? tr('TastyLife member') : null;

  /// Local file path of a photo the customer picked (image_picker).
  String? _avatarFilePath;

  String? get avatarFilePath => _avatarFilePath;

  /// The chosen stock avatar, until the customer picks their own photo.
  ///
  /// A local preference, not part of the account: the backend has no avatar
  /// and inventing one that appears to be stored would be a claim about a
  /// profile that does not exist.
  String _avatarUrl = avatarChoices.first;

  String get avatarUrl => _avatarUrl;

  static const List<String> avatarChoices = [
    'https://images.unsplash.com/photo-1494790108377-be9c29b29330?w=200&q=80',
    'https://images.unsplash.com/photo-1500648767791-00dcc994a43e?w=200&q=80',
    'https://images.unsplash.com/photo-1438761681033-6461ffad8d80?w=200&q=80',
    'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=200&q=80',
    'https://images.unsplash.com/photo-1534528741775-53994a69daeb?w=200&q=80',
    'https://images.unsplash.com/photo-1531427186611-ecfd6d936c79?w=200&q=80',
  ];

  void setAvatarUrl(String url) {
    _avatarUrl = url;
    _avatarFilePath = null;
    notifyListeners();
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
          (a) => SavedAddress(id: a.id, label: a.displayLabel, line: a.address),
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
      label: point.label,
      line: point.line,
    );
  }

  /// What the header shows. "Choose delivery location" is not a placeholder
  /// address - it is the action the customer still has to take.
  String get addressLabel => deliveryPoint?.label ?? tr('Choose delivery location');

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
  }) async {
    final session = _session;
    if (session == null || !session.isAuthenticated) return false;

    final point = session.deliveryPoint;
    final latitude = lat ?? point?.lat;
    final longitude = lng ?? point?.lng;

    if (latitude == null || longitude == null) return false;

    final result = await session.addAddress(
      AddressDraft(address: line, lat: latitude, lng: longitude, label: label),
    );

    return result.isSuccess;
  }

  /// Change a saved address. Returns false when there is no account to change
  /// it on.
  Future<bool> updateAddress(String id, {String? label, String? line, double? lat, double? lng}) async {
    final session = _session;
    if (session == null || !session.isAuthenticated) return false;

    // New coordinates when the customer moved the address (audit CA-02); an
    // edit used to change the text and keep the old position.
    final result = await session.updateAddress(id, address: line, label: label, lat: lat, lng: lng);

    return result.isSuccess;
  }

  Future<bool> deleteAddress(String id) async {
    final session = _session;
    if (session == null || session.addresses.length <= 1) return false;

    final result = await session.auth.deleteAddress(id);
    if (result.isSuccess) await session.refreshAddresses();

    return result.isSuccess;
  }

  /// Restores every preference this class owns to its first-run value.
  ///
  /// Part of "Reset demo" in Settings, so a demonstration can be restarted
  /// cleanly without reinstalling. See [CartController.resetDemo].
  void resetDemo() {
    // A locally picked photo must not survive the reset.
    _avatarFilePath = null;
    _restaurantLayout = RestaurantListLayout.list;
    // Identity and addresses are the session's, not this class's - "Reset
    // demo" restarts the launch rather than inventing a customer.
    setLanguage(AppLanguage.francais);
    _themeMode = ThemeMode.system;

    // Wallet, top-ups, payment methods and transactions
    _balanceFc = 45800;
    _monthlyToppedUpFc = 291766;
    _methods
      ..clear()
      ..addAll(_seedMethods);
    _transactions
      ..clear()
      ..addAll(_seedTransactions);

    notifyListeners();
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
      final language = AppLanguageX.fromCode(saved) ??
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
      final match = AppLanguageX.fromCode(locale.languageCode);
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

  // ─── Wallet ─────────────────────────────────────────────────────────
  int _balanceFc = 45800;
  int get balanceFc => _balanceFc;
  double get balanceUsd => _balanceFc / _usdToCdf;

  /// Monthly top-up ceiling and how much of it has been used this month.
  /// Surfaced as "Monthly Remaining Limit" on the Add money screen and used
  /// to validate a requested top-up.
  final int _monthlyTopUpLimitFc = 2000000;
  int _monthlyToppedUpFc = 291766;

  /// FC the customer may still top up this month.
  int get monthlyTopUpRemainingFc =>
      (_monthlyTopUpLimitFc - _monthlyToppedUpFc).clamp(0, _monthlyTopUpLimitFc);

  static const List<PaymentMethod> _seedMethods = <PaymentMethod>[
    PaymentMethod(icon: Icons.smartphone, label: 'Orange Money', sub: '+243 89 *** **45'),
    PaymentMethod(icon: Icons.smartphone, label: 'Airtel Money', sub: '+243 99 *** **12'),
    PaymentMethod(icon: Icons.credit_card, label: 'Visa', sub: '•••• 4242'),
    PaymentMethod(icon: Icons.payments, label: 'Cash on delivery', sub: 'Pay the driver'),
  ];
  final List<PaymentMethod> _methods = <PaymentMethod>[..._seedMethods];
  List<PaymentMethod> get paymentMethods => List.unmodifiable(_methods);

  static const List<WalletTx> _seedTransactions = <WalletTx>[
    WalletTx(label: 'Shawar’Mama', amountFc: -12500, sub: 'Today · 19:42', icon: Icons.restaurant),
    WalletTx(label: 'Wallet top-up', amountFc: 25000, sub: 'Yesterday · 09:11', icon: Icons.add),
    WalletTx(label: 'Burger Lab', amountFc: -18200, sub: 'May 20 · 20:30', icon: Icons.restaurant),
    WalletTx(label: 'Referral bonus', amountFc: 5000, sub: 'May 18 · 14:02', icon: Icons.card_giftcard),
  ];
  final List<WalletTx> _transactions = <WalletTx>[..._seedTransactions];
  List<WalletTx> get transactions => List.unmodifiable(_transactions);

  /// Add [fc] to the wallet via [method]. Returns false (without mutating)
  /// when the amount is invalid or would exceed the monthly top-up limit.
  bool topUp(int fc, {required String method}) {
    if (fc <= 0 || fc > monthlyTopUpRemainingFc) return false;
    _balanceFc += fc;
    _monthlyToppedUpFc += fc;
    _transactions.insert(0, WalletTx(
      label: 'Wallet top-up',
      amountFc: fc,
      sub: 'Just now · $method',
      icon: Icons.add,
    ));
    notifyListeners();
    return true;
  }

  /// Send credit to another user. Returns false if the wallet can't cover it.
  bool sendCredit({required int fc, required String recipient}) {
    if (fc <= 0 || fc > _balanceFc) return false;
    _balanceFc -= fc;
    _transactions.insert(0, WalletTx(
      label: 'Sent to $recipient',
      amountFc: -fc,
      sub: 'Just now · Transfer',
      icon: Icons.send,
    ));
    notifyListeners();
    return true;
  }

  void addPaymentMethod(PaymentMethod method) {
    _methods.add(method);
    notifyListeners();
  }
}
