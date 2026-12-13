import 'dart:async';
import 'dart:convert';
import 'dart:math' show min;

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../api/app_version.dart';
import '../../api/result.dart';
import '../../domain/models/catalogue_models.dart';
import '../../domain/models/customer_models.dart';
import '../../domain/models/notification_models.dart';
import '../../domain/models/order_models.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../../services/location_provider.dart';
import '../../state/local_store.dart';
import '../../l10n/tr.dart';

/// Whether the app is still working it out, browsing as a guest, or signed in.
enum SessionStatus { starting, guest, authenticated }

/// How discovery is going for the currently chosen point.
enum DiscoveryStatus { idle, loading, loaded, failed }

/// Where the customer wants their order delivered.
///
/// Either one of their saved addresses or a temporary point they are browsing
/// from. The distinction matters: a guest choosing "use my location" must be
/// able to see who delivers there without anything being written to an
/// account, and an order can only be placed to a saved address because that is
/// what the driver is given.
@immutable
class DeliveryPoint {
  const DeliveryPoint({
    required this.lat,
    required this.lng,
    required String label,
    String line = '',
    this.addressId,
    this.instructions,
  })  : rawLabel = label,
        rawLine = line;

  factory DeliveryPoint.fromAddress(CustomerAddress address) => DeliveryPoint(
        lat: address.lat,
        lng: address.lng,
        label: address.displayLabel,
        line: address.address,
        addressId: address.id,
        instructions: address.instructions,
      );

  final double lat;
  final double lng;

  /// As given: for a point the app named ("Pinned location", the test
  /// location), the English words, so they are shown in whatever language
  /// the customer picks later (TL-001). They used to be stored already
  /// translated, and stayed in the language of the day they were made.
  final String rawLabel;
  final String rawLine;

  /// The name shown. A saved address keeps its own; a point the app named is
  /// put in the customer's language each time it is read.
  String get label => isSaved ? rawLabel : tr(rawLabel);

  /// The street line shown; the same rule as [label].
  String get line => isSaved ? rawLine : tr(rawLine);

  /// Null for a temporary point. Checkout needs a saved address, so this is
  /// what decides whether the customer is asked to save one first.
  final String? addressId;

  /// The note the driver is given - "blue gate, ask for the concierge".
  /// Saved with the address, and overridable for one order at checkout.
  final String? instructions;

  bool get isSaved => addressId != null;

  /// A position somebody actually chose for this place: the phone's own
  /// location, or a pin moved on the map (staging QA R2, P6). Not the test
  /// location, not a city or a point the app picked: a new address typed
  /// while one of those is in use would be saved there silently, which is
  /// how "barsa" ended up on the Gombe test spot.
  bool get isLocatedOrPinned => !isSaved && (rawLabel == currentLocation || rawLabel == pinnedLocation);

  /// The test build's stand-in for the phone (AppConfig.simulateLocation).
  bool get isTestLocation => !isSaved && rawLabel == testLocation;

  /// The names the app gives a point, in English; strings_fr.dart has them.
  static const pinnedLocation = 'Pinned location';
  static const currentLocation = 'Current location';
  static const testLocation = 'Test location (Gombe, Kinshasa)';
  static const simulatedLine = 'Simulated for testing, not your phone’s location';
  static const phoneLocationLine = 'Using your phone’s location';

  /// What is kept on the phone so the choice survives Android closing the
  /// app (audit CA-20). Coordinates and the words the customer chose; no
  /// name, no phone number.
  Map<String, dynamic> toJson() => {
        'lat': lat,
        'lng': lng,
        'label': rawLabel,
        'line': rawLine,
        'address_id': addressId,
        'instructions': instructions,
      };

  static DeliveryPoint? fromJson(Object? json) {
    if (json is! Map) return null;
    final lat = json['lat'];
    final lng = json['lng'];
    final label = json['label'];
    if (lat is! num || lng is! num || label is! String) return null;
    return DeliveryPoint(
      lat: lat.toDouble(),
      lng: lng.toDouble(),
      label: label,
      line: json['line'] as String? ?? '',
      addressId: json['address_id'] as String?,
      instructions: json['instructions'] as String?,
    );
  }
}

/// Who the customer is, where they are, and what the backend says is nearby.
///
/// The one place the rest of the app asks those questions. Guest is a real
/// state here rather than "signed in with empty fields": a profile with no
/// name and a zero balance renders as an account that has lost its points,
/// which is worse than showing nothing and an invitation to sign in.
class CustomerSession extends ChangeNotifier {
  CustomerSession({
    required AuthRepository auth,
    required DiscoveryRepository discovery,
    required LoyaltyRepository loyalty,
    required OrderingRepository ordering,
    required LocationProvider location,
    this.deviceName = 'customer-app',
    LocalStore? memory,
    this.chooseLocationOnStart = false,
    this.restoreRetryDelays = const [
      Duration(seconds: 10),
      Duration(seconds: 30),
      Duration(minutes: 1),
      Duration(minutes: 2),
    ],
  })  : _auth = auth,
        _discovery = discovery,
        _loyalty = loyalty,
        _ordering = ordering,
        _location = location,
        _memory = memory;

  final AuthRepository _auth;
  final DiscoveryRepository _discovery;
  final LoyaltyRepository _loyalty;
  final OrderingRepository _ordering;
  final LocationProvider _location;
  final String deviceName;

  /// Start from the location provider's point when nothing was chosen yet.
  ///
  /// Only a test build that simulates its location turns this on, so the
  /// restaurants appear without a tester having to pick a place first.
  final bool chooseLocationOnStart;

  /// Where the chosen delivery point is kept between launches (audit CA-20).
  /// Null in tests that do not care, and then nothing is kept.
  final LocalStore? _memory;

  static const _pointKey = 'tastylife.delivery_point';

  /// The last restaurant list read, with the place it was read for, shown
  /// at once on the next launch while it is read again (plan F8).
  static const _listKey = 'tastylife.restaurant_list';

  /// How old a kept list may be and still be shown while the new one loads.
  /// Older than this, the places and their states have moved on too much:
  /// grey placeholders are more honest.
  static const keptListMaxAge = Duration(hours: 3);

  AuthRepository get auth => _auth;
  DiscoveryRepository get discovery => _discovery;
  LoyaltyRepository get loyalty => _loyalty;
  OrderingRepository get ordering => _ordering;

  SessionStatus _status = SessionStatus.starting;
  CustomerProfile? _profile;
  List<CustomerAddress> _addresses = const [];
  DeliveryPoint? _point;
  LoyaltyBalance? _loyaltyBalance;
  List<CustomerOrder> _activeOrders = const [];

  DiscoveryStatus _discoveryStatus = DiscoveryStatus.idle;
  List<ServiceableRestaurant> _restaurants = const [];
  ApiFailure? _discoveryFailure;
  LocationProblem? _locationProblem;
  bool _locating = false;

  SessionStatus get status => _status;
  bool get isAuthenticated => _status == SessionStatus.authenticated;
  bool get isGuest => _status == SessionStatus.guest;
  bool get isStarting => _status == SessionStatus.starting;

  /// Null for a guest, always. Nothing downstream can render a name that was
  /// never given.
  CustomerProfile? get profile => _profile;

  /// Empty for a guest. Not a seeded "Home" and "Work" that belong to nobody.
  List<CustomerAddress> get addresses => List.unmodifiable(_addresses);

  DeliveryPoint? get deliveryPoint => _point;
  bool get hasDeliveryPoint => _point != null;

  /// Null until the backend has been asked. A guest sees an invitation to
  /// sign in where a balance would be, not a zero.
  LoyaltyBalance? get loyaltyBalance => _loyaltyBalance;

  /// The newest order on its way, or null.
  CustomerOrder? get activeOrder => _activeOrders.isEmpty ? null : _activeOrders.first;

  /// Every order on its way, newest first (HungerStation pass: a customer
  /// may have a few at once). Empty when the server says nothing is.
  List<CustomerOrder> get activeOrders => List.unmodifiable(_activeOrders);

  DiscoveryStatus get discoveryStatus => _discoveryStatus;
  List<ServiceableRestaurant> get restaurants => List.unmodifiable(_restaurants);
  ApiFailure? get discoveryFailure => _discoveryFailure;
  LocationProblem? get locationProblem => _locationProblem;
  bool get isLocating => _locating;

  /// True while a list kept from before (an earlier launch, or this place
  /// chosen earlier) is on screen and the new one is being read.
  bool get isRefreshingKeptList => _showingKeptList;

  /// True when we asked and the answer was "nobody delivers there".
  bool get isOutsideCoverage =>
      _discoveryStatus == DiscoveryStatus.loaded && _restaurants.isEmpty && hasDeliveryPoint;

  // --- Startup ---------------------------------------------------------------

  /// Decide, once, whether this launch is a guest or a returning customer.
  ///
  /// Always resolves to something browsable. A failed restore is a guest, not
  /// an error screen: somebody opening a food app on a bad connection should
  /// still reach the menu.
  AppUpdate _update = AppUpdate.none;
  bool _updatePromptDismissed = false;

  /// The server no longer serves this version (audit G-116).
  bool get updateRequired => _update == AppUpdate.required;

  /// A newer version is recommended and the customer has not said "later"
  /// on this launch (RM-42).
  bool get updateSuggested => _update == AppUpdate.available && !_updatePromptDismissed;

  /// "Later": the suggestion comes back on the next launch.
  void dismissUpdatePrompt() {
    if (_updatePromptDismissed) return;
    _updatePromptDismissed = true;
    notifyListeners();
  }

  Future<void> bootstrap() async {
    // Asked first; no answer (no signal) lets the customer carry on.
    try {
      _update = (await _discovery.versionCheck(appVersion)).valueOrNull ?? AppUpdate.none;
    } catch (_) {
      // Never a reason to keep a customer out.
    }

    Result<RestoredSession> restored;

    try {
      restored = await _auth.restore();

      /*
       * No signal at launch is not a signed-out customer (audit CA-05).
       * A failure that could be the network is tried again a couple of times
       * before giving up for this launch; the token is kept either way, so the
       * next launch restores the session.
       */
      for (final wait in const [Duration(seconds: 1), Duration(seconds: 3)]) {
        final failure = restored.failureOrNull;
        if (failure == null || !failure.code.isRetryable) break;
        await Future<void>.delayed(wait);
        restored = await _auth.restore();
      }
    } catch (_) {
      /*
       * Anything at all - secure storage unavailable, a platform channel that
       * is not there, a decode that went wrong.
       *
       * Whatever happened, the answer is the same: this launch is a guest.
       * Letting it throw would leave the app on the splash screen forever,
       * which is the one outcome worse than being signed out.
       */
      _status = SessionStatus.guest;
      notifyListeners();
      return;
    }

    restored.fold(
      (session) {
        _profile = session.customer;
        _addresses = session.addresses;
        _status = SessionStatus.authenticated;
      },
      (failure) {
        _status = SessionStatus.guest;

        // Still no answer after the retries above. The token is kept, and the
        // session comes back by itself as soon as the server answers, rather
        // than only at the next launch (RM-41).
        _restorePending = failure.code.isRetryable;
      },
    );

    // Where the customer chose last time, if Android closed the app since
    // (audit CA-20); otherwise their default address.
    _point = await _rememberedPoint() ?? (isAuthenticated ? _defaultPointFor(_addresses) : _point);
    await _restoreKeptList();

    notifyListeners();

    if (_status == SessionStatus.guest && _point != null) {
      unawaited(refreshDiscovery());
    }

    if (_status == SessionStatus.authenticated) {
      // Not awaited as part of becoming signed-in: Home should render from the
      // restored session rather than waiting on two more round trips.
      unawaited(refreshLoyalty());
      unawaited(refreshActiveOrder());
      unawaited(refreshDiscovery());
      unawaited(keepSignedIn());
    }

    if (_restorePending) _scheduleRestoreRetry();

    if (chooseLocationOnStart && _point == null) {
      unawaited(useCurrentLocation());
    }
  }

  // --- Staying signed in (RM-41) ---------------------------------------------

  /// How long to wait between tries at restoring a sign-in the server could
  /// not be asked about at launch. The last wait repeats.
  final List<Duration> restoreRetryDelays;

  bool _restorePending = false;
  bool _restoring = false;
  int _restoreTries = 0;
  Timer? _restoreTimer;

  /// A sign-in kept on the phone that the server could not confirm at launch:
  /// no signal, a timeout, the server down. The customer browses as a guest
  /// meanwhile, and the session comes back by itself once the server answers.
  bool get restorePending => _restorePending;

  void _scheduleRestoreRetry() {
    _restoreTimer?.cancel();
    if (!_restorePending || restoreRetryDelays.isEmpty) return;

    final wait = restoreRetryDelays[min(_restoreTries, restoreRetryDelays.length - 1)];
    _restoreTimer = Timer(wait, () => unawaited(retryRestore()));
  }

  void _cancelRestore() {
    _restorePending = false;
    _restoreTries = 0;
    _restoreTimer?.cancel();
    _restoreTimer = null;
  }

  /// Ask the server again about the sign-in kept on the phone.
  ///
  /// Called on a timer while it is pending, and when the app comes back to
  /// the foreground. Does nothing once the customer is signed in, or once the
  /// server has said the token is no longer good.
  Future<void> retryRestore() async {
    if (!_restorePending || _restoring || isAuthenticated) return;
    _restoring = true;
    _restoreTimer?.cancel();

    Result<RestoredSession>? restored;
    try {
      restored = await _auth.restore();
    } catch (_) {
      // Secure storage or a platform channel failed: nothing to retry.
      restored = null;
    } finally {
      _restoring = false;
    }

    // Signed in or out some other way while this was on its way.
    if (!_restorePending || isAuthenticated) return;

    final failure = restored?.failureOrNull;
    if (restored != null && failure != null && failure.code.isRetryable) {
      _restoreTries++;
      _scheduleRestoreRetry();
      return;
    }

    _cancelRestore();

    final session = restored?.valueOrNull;
    if (session == null) {
      // The server refused the token (the repository removed it): a guest,
      // which is what the customer already sees.
      notifyListeners();
      return;
    }

    _profile = session.customer;
    _addresses = session.addresses;
    _status = SessionStatus.authenticated;

    // Somebody who chose where they are while this was pending keeps it.
    final hadPoint = _point != null;
    _point ??= _defaultPointFor(_addresses);

    notifyListeners();

    unawaited(refreshLoyalty());
    unawaited(refreshActiveOrder());
    if (!hadPoint && _point != null) unawaited(refreshDiscovery());
    unawaited(keepSignedIn());
  }

  /// Swap the token for a new one when it is due (RM-41), so a customer who
  /// keeps using the app is never signed out because thirty days passed.
  ///
  /// Never fails the app: a failed swap leaves the old token, still working,
  /// and is tried again next time.
  Future<void> keepSignedIn() async {
    if (!isAuthenticated) return;

    try {
      await _auth.refreshTokenIfDue();
    } catch (_) {
      // Tried again at the next launch or return to the app.
    }
  }

  /// The app came back to the foreground: a sign-in that could not be
  /// confirmed is tried again at once, and a signed-in token is kept fresh.
  Future<void> onAppResumed() async {
    if (_restorePending) {
      _restoreTries = 0;
      await retryRestore();
      return;
    }

    await keepSignedIn();
  }

  @override
  void dispose() {
    _restoreTimer?.cancel();
    super.dispose();
  }

  DeliveryPoint? _defaultPointFor(List<CustomerAddress> addresses) {
    if (addresses.isEmpty) return null;

    // The address flagged default comes first: it is what the server says
    // after the customer changes it, while the profile copy is from sign-in.
    final preferred = addresses.firstWhere(
      (a) => a.isDefault,
      orElse: () => addresses.firstWhere(
        (a) => a.id == _profile?.defaultAddressId,
        orElse: () => addresses.first,
      ),
    );

    return DeliveryPoint.fromAddress(preferred);
  }

  /// The point kept from the last launch, still valid for who is signed in.
  ///
  /// A saved address is taken fresh from the account, so an edit made on
  /// another phone wins, and one that has since been deleted is dropped. A
  /// saved address is never restored for a guest: it belonged to an account.
  Future<DeliveryPoint?> _rememberedPoint() async {
    final memory = _memory;
    if (memory == null) return null;

    DeliveryPoint? kept;
    try {
      final raw = await memory.getString(_pointKey);
      kept = raw == null ? null : DeliveryPoint.fromJson(jsonDecode(raw));
    } catch (_) {
      return null;
    }

    if (kept == null) return null;
    _savedPoint = kept;

    final addressId = kept.addressId;
    if (addressId == null) return kept;
    if (!isAuthenticated) return null;

    for (final address in _addresses) {
      if (address.id == addressId) return DeliveryPoint.fromAddress(address);
    }

    return null;
  }

  /// The last point written, so a notification that changed something else
  /// does not write again.
  DeliveryPoint? _savedPoint;

  @override
  void notifyListeners() {
    super.notifyListeners();
    _keepPoint();
  }

  void _keepPoint() {
    final memory = _memory;
    final point = _point;
    if (memory == null || _status == SessionStatus.starting || identical(point, _savedPoint)) return;

    _savedPoint = point;
    unawaited(() async {
      try {
        if (point == null) {
          await memory.remove(_pointKey);
          // The list was read for that place: it goes with it.
          await memory.remove(_listKey);
        } else {
          await memory.setString(_pointKey, jsonEncode(point.toJson()));
        }
      } catch (_) {
        // Not kept; the customer chooses again after a restart.
      }
    }());
  }

  // --- Location and discovery ------------------------------------------------

  /// Where the phone is, if it can say precisely enough to deliver to.
  ///
  /// Changes nothing: the address screen uses it to move the pin, and the
  /// customer still confirms (audit CA-01).
  Future<LocationResult> locateDevice() async {
    _locating = true;
    _locationProblem = null;
    notifyListeners();

    final result = await _location.current();
    _locating = false;

    final fix = result.fix;
    if (fix != null && !fix.isPreciseEnough) {
      /*
       * A position accurate to kilometres is not a delivery address.
       *
       * Accepting it would mean showing restaurants that cannot reach the
       * customer, and eventually sending a driver to the middle of a
       * neighbourhood. Better to say so and offer the map instead.
       */
      _locationProblem = LocationProblem.unavailable;
      notifyListeners();
      return const LocationResult.problem(LocationProblem.unavailable);
    }

    _locationProblem = result.problem;
    notifyListeners();
    return result;
  }

  /// Browse from wherever the phone is, without saving anything.
  Future<LocationProblem?> useCurrentLocation() async {
    final result = await locateDevice();
    final fix = result.fix;
    if (fix == null) return result.problem;

    _point = DeliveryPoint(
      lat: fix.lat,
      lng: fix.lng,
      // English here, translated when shown (TL-001; see DeliveryPoint.label).
      label: fix.isSimulated ? DeliveryPoint.testLocation : DeliveryPoint.currentLocation,
      line: fix.isSimulated ? DeliveryPoint.simulatedLine : DeliveryPoint.phoneLocationLine,
    );

    notifyListeners();
    await refreshDiscovery();
    return null;
  }

  /// Use a point the customer dropped on the map or found with the phone's
  /// location (audit CA-01). Not saved to any account.
  Future<void> useTemporaryPoint({
    required double lat,
    required double lng,
    required String label,
    String line = '',
    String? instructions,
  }) async {
    _locationProblem = null;
    _point = DeliveryPoint(
      lat: lat,
      lng: lng,
      label: label,
      line: line,
      instructions: instructions == null || instructions.trim().isEmpty ? null : instructions.trim(),
    );
    notifyListeners();
    await refreshDiscovery();
  }

  /// Deliver to one of the customer's own saved addresses.
  Future<void> selectAddress(String addressId) async {
    CustomerAddress? address;

    for (final candidate in _addresses) {
      if (candidate.id == addressId) address = candidate;
    }

    if (address == null) return;

    _point = DeliveryPoint.fromAddress(address);
    _locationProblem = null;
    notifyListeners();
    await refreshDiscovery();
  }

  /// Ask the backend who can reach the chosen point.
  ///
  /// The previous results are cleared first, deliberately. Leaving them on
  /// screen while the new answer loads means a customer can tap a restaurant
  /// that does not deliver to the address they just switched to.
  int _discoveryRequest = 0;

  /// The place the list on screen was read for.
  DeliveryPoint? _discoveryPoint;

  ///
  /// [quiet] is for reading the same place again - back from the background,
  /// a pull to refresh, before checkout (customer app audit P0 item 2): the
  /// list stays on screen while it is asked, and a failed read keeps it
  /// rather than replacing it with an error.
  Future<void> refreshDiscovery({bool quiet = false}) async {
    final point = _point;

    if (point == null) {
      _restaurants = const [];
      _discoveryStatus = DiscoveryStatus.idle;
      notifyListeners();
      return;
    }

    final shown = _discoveryPoint;
    final keep = quiet &&
        _discoveryStatus == DiscoveryStatus.loaded &&
        shown != null &&
        shown.lat == point.lat &&
        shown.lng == point.lng;

    // A place other than the one on screen, read before for exactly this
    // point (an earlier launch, or chosen earlier): its list shows at once
    // and is read again behind it (plan F8). Never another place's list -
    // that is what clearing above protects against - and not when the
    // customer chooses the place already on screen again, which asks afresh.
    final rereading = shown != null &&
        _discoveryStatus == DiscoveryStatus.loaded &&
        shown.lat == point.lat &&
        shown.lng == point.lng;
    final kept = keep || rereading ? null : _keptListFor(point);

    if (kept != null) {
      _restaurants = kept;
      _discoveryStatus = DiscoveryStatus.loaded;
      _discoveryFailure = null;
      _discoveryPoint = point;
      _showingKeptList = true;
      notifyListeners();
    } else if (!keep) {
      _discoveryStatus = DiscoveryStatus.loading;
      _restaurants = const [];
      _discoveryFailure = null;
      _showingKeptList = false;
      notifyListeners();
    }

    final asked = ++_discoveryRequest;
    final result = await _discovery.restaurants(lat: point.lat, lng: point.lng);

    // Only the newest question's answer counts (audit CA-19): a slow answer
    // for the previous point used to overwrite the list for the new one.
    if (asked != _discoveryRequest) return;

    if ((keep || kept != null) && result.valueOrNull == null) {
      // No answer: the list on screen stays rather than an error.
      if (_showingKeptList) {
        _showingKeptList = false;
        notifyListeners();
      }
      return;
    }

    _discoveryPoint = point;
    _showingKeptList = false;

    result.fold(
      (list) {
        _restaurants = list;
        _discoveryStatus = DiscoveryStatus.loaded;
        _keepList(point, list);
      },
      (failure) {
        _discoveryFailure = failure;
        _discoveryStatus = DiscoveryStatus.failed;
      },
    );

    notifyListeners();
  }

  // --- Lists kept for an instant start (plan F8) ----------------------------

  /// Lists read this launch, by exact point, so going back to a place shows
  /// its restaurants at once. A few places at most.
  final Map<String, _KeptList> _keptLists = {};
  static const _keptListCount = 5;
  bool _showingKeptList = false;

  /// The clock for kept lists, replaceable in tests.
  @visibleForTesting
  DateTime Function() listClock = DateTime.now;

  static String _placeKey(double lat, double lng) => '$lat,$lng';

  List<ServiceableRestaurant>? _keptListFor(DeliveryPoint point) {
    final kept = _keptLists[_placeKey(point.lat, point.lng)];
    if (kept == null) return null;
    if (listClock().difference(kept.readAt) > keptListMaxAge) return null;
    return kept.restaurants;
  }

  /// Keep [list] for [point]: in memory, and on the phone for the next
  /// launch. Only a list with restaurants in it: "nobody delivers here" is
  /// asked again rather than shown from memory.
  void _keepList(DeliveryPoint point, List<ServiceableRestaurant> list) {
    if (list.isEmpty) return;
    final readAt = listClock();
    final key = _placeKey(point.lat, point.lng);
    _keptLists.remove(key);
    _keptLists[key] = _KeptList(list, readAt);
    while (_keptLists.length > _keptListCount) {
      _keptLists.remove(_keptLists.keys.first);
    }

    final memory = _memory;
    // Only rows exactly as the API sent them can be written down.
    if (memory == null || list.any((r) => r.source == null)) return;
    unawaited(() async {
      try {
        await memory.setString(
          _listKey,
          jsonEncode({
            'lat': point.lat,
            'lng': point.lng,
            'read_at': readAt.toUtc().toIso8601String(),
            'restaurants': [for (final r in list) r.source],
          }),
        );
      } catch (_) {
        // Not kept: the next launch shows grey placeholders instead.
      }
    }());
  }

  /// The list kept on the phone from the last launch, if it was read for
  /// the place the customer is at now and is recent enough.
  Future<void> _restoreKeptList() async {
    final memory = _memory;
    final point = _point;
    if (memory == null || point == null) return;
    try {
      final raw = await memory.getString(_listKey);
      if (raw == null) return;
      final json = jsonDecode(raw);
      if (json is! Map) return;
      if (json['lat'] != point.lat || json['lng'] != point.lng) return;
      final readAt = DateTime.tryParse(json['read_at'] as String? ?? '');
      if (readAt == null || listClock().difference(readAt) > keptListMaxAge) return;
      final rows = ((json['restaurants'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ServiceableRestaurant.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false);
      if (rows.isEmpty) return;
      _keptLists[_placeKey(point.lat, point.lng)] = _KeptList(rows, readAt);
    } catch (_) {
      // Unreadable: grey placeholders, then the list as usual.
    }
  }

  // --- Signing in ------------------------------------------------------------

  Future<Result<OtpChallenge>> requestLoginCode(String phone) => _auth.requestLoginCode(phone);

  Future<Result<CustomerProfile>> verifyLoginCode({
    required String phone,
    required String code,
  }) async {
    final result = await _auth.verifyLoginCode(
      phone: phone,
      code: code,
      deviceName: deviceName,
    );

    return _adopt(result);
  }

  Future<Result<OtpChallenge>> beginSignup(SignupDraft draft) => _auth.beginSignup(draft);

  Future<Result<CustomerProfile>> verifySignup({
    required String phone,
    required String code,
    String? registrationId,
  }) async {
    final result = await _auth.verifySignup(
      phone: phone,
      code: code,
      deviceName: deviceName,
      registrationId: registrationId,
    );

    return _adopt(result);
  }

  /// Take on a verified session and load what belongs to it.
  Future<Result<CustomerProfile>> _adopt(Result<AuthSession> result) async {
    return result.fold(
      (session) async {
        _cancelRestore();
        _profile = session.customer;
        _status = SessionStatus.authenticated;

        final addresses = await _auth.addresses();
        _addresses = addresses.valueOrNull ?? [if (session.address != null) session.address!];

        /*
         * The point is only replaced when there is nothing chosen yet.
         *
         * Somebody who browsed from their current location and then signed in
         * at checkout has already told us where they are; moving them to a
         * saved address behind the sign-in sheet would silently change what
         * they are about to order and where it would go.
         */
        _point ??= _defaultPointFor(_addresses);

        notifyListeners();

        unawaited(refreshLoyalty());
        unawaited(refreshActiveOrder());

        return Success(session.customer);
      },
      (failure) async => Failure<CustomerProfile>(failure),
    );
  }

  /// Register an address for a customer who signed up without one, or who is
  /// checking out from a temporary point.
  Future<Result<CustomerAddress>> addAddress(AddressDraft draft, {bool makeDefault = true}) async {
    final result = await _auth.createAddress(draft, makeDefault: makeDefault);

    final address = result.valueOrNull;

    if (address != null) {
      _addresses = [..._addresses.where((a) => a.id != address.id), address];
      _point = DeliveryPoint.fromAddress(address);
      notifyListeners();
      unawaited(refreshDiscovery());
      // A new default takes the flag off the old one on the server; read the
      // list back, as makeDefaultAddress does, so two are never shown as
      // the default.
      if (address.isDefault) await refreshAddresses();
    }

    return result;
  }

  /// Change one of the customer's saved addresses.
  Future<Result<CustomerAddress>> updateAddress(
    String addressId, {
    String? address,
    String? label,
    double? lat,
    double? lng,
    String? instructions,
  }) async {
    final result = await _auth.updateAddress(
      addressId,
      address: address,
      label: label,
      lat: lat,
      lng: lng,
      instructions: instructions,
    );

    final updated = result.valueOrNull;

    if (updated != null) {
      _addresses = [
        for (final existing in _addresses) existing.id == updated.id ? updated : existing,
      ];

      // Keep delivering to it if that is where the order was going.
      if (_point?.addressId == updated.id) {
        _point = DeliveryPoint.fromAddress(updated);
      }

      notifyListeners();
      unawaited(refreshDiscovery());
    }

    return result;
  }

  Future<void> refreshAddresses() async {
    if (!isAuthenticated) return;

    final result = await _auth.addresses();
    final list = result.valueOrNull;

    if (list != null) {
      _addresses = list;
      notifyListeners();
    }
  }

  /// Make one saved address the account's default (audit CA-28): the one
  /// chosen on every phone the customer signs in on.
  Future<ApiFailure?> makeDefaultAddress(String addressId) async {
    if (!isAuthenticated) return null;

    final result = await _auth.makeDefault(addressId);
    final failure = result.failureOrNull;
    if (failure != null) return failure;

    // The server moves the flag off the old default; the list is read back
    // rather than guessed.
    await refreshAddresses();
    return null;
  }

  /// Delete a saved address (audit CA-28). When it was where the order was
  /// going, the order goes to the account's default instead.
  Future<ApiFailure?> deleteAddress(String addressId) async {
    if (!isAuthenticated) return null;

    final result = await _auth.deleteAddress(addressId);
    final failure = result.failureOrNull;
    if (failure != null) return failure;

    _addresses = [for (final a in _addresses) if (a.id != addressId) a];
    await refreshAddresses();

    if (_point?.addressId == addressId) {
      _point = _defaultPointFor(_addresses);
      notifyListeners();
      unawaited(refreshDiscovery());
    }

    return null;
  }

  Future<void> refreshLoyalty() async {
    if (!isAuthenticated) return;

    final result = await _loyalty.balance();
    final balance = result.valueOrNull;

    if (balance != null) {
      _loyaltyBalance = balance;
      notifyListeners();
    }
  }

  Future<void> refreshActiveOrder() async {
    if (!isAuthenticated) {
      _activeOrders = const [];
      return;
    }

    final result = await _ordering.activeOrders();

    result.fold(
      (orders) {
        _activeOrders = List.unmodifiable(orders);
        _activeOrderFailure = null;
        notifyListeners();
      },
      (failure) => _activeOrderFailure = failure,
    );
  }

  ApiFailure? _activeOrderFailure;

  /// Why the active order could not be read, until the next success
  /// (audit CA-25): "nothing on its way" is only true when the server said so.
  ApiFailure? get activeOrderFailure => _activeOrderFailure;

  /// Remember the order that was just placed without another round trip.
  ///
  /// Put first, beside the orders already on their way: placing one more
  /// does not hide the others.
  void adoptPlacedOrder(CustomerOrder order) {
    _activeOrders = List.unmodifiable([
      order,
      for (final other in _activeOrders)
        if (other.id != order.id) other,
    ]);
    notifyListeners();
  }

  // --- Signing out -----------------------------------------------------------

  Future<void> logout() async {
    await _auth.logout();
    _becomeGuest();
  }

  /// Delete the account (audit G-61). On success the customer is a guest
  /// on this phone, with nothing of theirs left behind.
  Future<Result<String?>> requestDeletionCode() => _auth.requestDeletionCode();

  Future<ApiFailure?> deleteAccount({required String code}) async {
    final result = await _auth.deleteAccount(code: code);
    final failure = result.failureOrNull;
    if (failure == null) _becomeGuest();
    return failure;
  }

  Future<Result<Map<String, dynamic>>> exportData() => _auth.exportData();

  /// Save name and email on the account (audit CA-28). Null on success.
  Future<ApiFailure?> updateProfile({required String firstName, required String lastName, String? email}) async {
    final result = await _auth.updateProfile(firstName: firstName, lastName: lastName, email: email);
    return result.fold<ApiFailure?>((profile) {
      _profile = profile;
      notifyListeners();
      return null;
    }, (f) => f);
  }

  Future<Result<List<String>>> favourites() => _auth.favourites();

  Future<Result<List<InboxNotification>>> notifications() => _auth.notifications();

  Future<Result<void>> markNotificationsRead({String? id}) => _auth.markNotificationsRead(id: id);

  Future<Result<NotificationSettings>> notificationSettings() => _auth.notificationSettings();

  Future<Result<NotificationSettings>> updateNotificationSettings({bool? orderUpdates, bool? offers}) =>
      _auth.updateNotificationSettings(orderUpdates: orderUpdates, offers: offers);

  Future<Result<void>> setFavourite(String restaurantId, {required bool favourite}) =>
      _auth.setFavourite(restaurantId, favourite: favourite);

  /// The token stopped working - revoked, expired, or the account suspended.
  ///
  /// Not an error screen and not a forced sign-in: the customer drops back to
  /// browsing, keeping whatever they had in their cart, and is asked to sign
  /// in again only when they try to confirm.
  /// The backend said this account is suspended (audit NF-096). Kept until
  /// the app has told the customer, once.
  bool _suspendedNotice = false;

  void markSuspended() {
    _suspendedNotice = true;
    notifyListeners();
  }

  /// True once after a suspension, so the message is shown a single time.
  bool takeSuspendedNotice() {
    final pending = _suspendedNotice;
    _suspendedNotice = false;
    return pending;
  }

  void onSessionEnded() {
    if (_status == SessionStatus.guest) return;
    _becomeGuest();
  }

  void _becomeGuest() {
    _cancelRestore();
    // A signed-out phone keeps no handover codes (audit NF-087).
    HandoverCodeKeeper.clear();
    // Nor the code chosen in "My codes" (plan A2): it may be theirs alone.
    ChosenDiscountCode.clear();
    _profile = null;
    _addresses = const [];
    _loyaltyBalance = null;
    _activeOrders = const [];
    _status = SessionStatus.guest;

    /*
     * The chosen point survives as a temporary one.
     *
     * Signing out should not also forget where somebody is standing - but the
     * saved-address identity has to go, or the next person to use the phone
     * sees the previous customer's street.
     */
    /*
     * A saved address goes entirely, coordinates included (audit CA-09): a
     * "current location" built from them was still the previous customer's
     * home, used to browse and shown on the map. The app asks where the
     * person is again instead.
     */
    final point = _point;

    if (point != null && point.isSaved) {
      _point = null;
      _keptLists.clear();
    }

    notifyListeners();
  }
}

/// A restaurant list and when it was read.
class _KeptList {
  const _KeptList(this.restaurants, this.readAt);

  final List<ServiceableRestaurant> restaurants;
  final DateTime readAt;
}
