import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/browse_models.dart';
import '../../domain/models/catalogue_models.dart';
import '../../models/restaurant.dart' as local;
import '../session/customer_session.dart';
import 'catalogue_assembler.dart';
import 'search_text.dart';

/// What the customer can order from, right now, where they are.
///
/// The screens used to read a bundled list, which meant every install showed
/// the same four restaurants whether or not any of them could reach the
/// person holding the phone. This answers the same question from the backend,
/// for the location they have chosen - so "who delivers here" is decided by
/// coverage and opening hours rather than by what shipped in the binary.
///
/// A menu is cached per branch and thrown away when the location changes. That
/// matters more than it sounds: a quote or a menu from the previous address is
/// a menu for a kitchen that may not reach the new one.
class CatalogueController extends ChangeNotifier {
  CatalogueController({required CustomerSession session}) : _session = session {
    _session.addListener(_onSessionChanged);
    _lastPointKey = _pointKey;
    // The restaurants' own offers for where the customer already is, unless
    // they were asked for before this got its turn: a second, later question
    // would make the first answer look out of date and drop it.
    if (_lastPointKey != null) {
      scheduleMicrotask(() {
        if (_dealsAsk == 0) unawaited(refreshDeals());
      });
    }
  }

  final CustomerSession _session;

  final Map<String, BranchMenu> _menus = {};
  final Map<String, DateTime> _menuReadAt = {};
  final Map<String, ApiFailure> _menuFailures = {};
  final Set<String> _loading = {};

  /// The offers restaurants run themselves (close-out), by branch, for the
  /// chosen place. A menu read later carries its own, fresher list.
  final Map<String, List<RestaurantDeal>> _deals = {};
  int _dealsAsk = 0;
  bool _disposed = false;

  /// How long a menu is trusted before it is read again (customer app audit
  /// P0 item 2). Menus used to be kept for the whole session, so a dish sold
  /// out, or a kitchen paused at 11:00, still looked the same at 11:40.
  static const menuMaxAge = Duration(minutes: 3);

  /// The clock, replaceable in tests.
  @visibleForTesting
  DateTime Function() clock = DateTime.now;

  String? _lastPointKey;

  @override
  void dispose() {
    _disposed = true;
    _session.removeListener(_onSessionChanged);
    super.dispose();
  }

  String? get _pointKey {
    final point = _session.deliveryPoint;
    return point == null ? null : '${point.lat},${point.lng}';
  }

  /// Drop every cached menu when the customer moves.
  ///
  /// Keeping them would let a customer open a menu, change address, and order
  /// from a branch that cannot reach them - the menu would look fine, because
  /// it was fetched when it was true.
  void _onSessionChanged() {
    if (_pointKey != _lastPointKey) {
      _lastPointKey = _pointKey;
      _menus.clear();
      _menuReadAt.clear();
      _menuFailures.clear();
      // Offers are per place too.
      _deals.clear();
      if (_lastPointKey != null) unawaited(refreshDeals());
    }

    notifyListeners();
  }

  /// The offers a branch's restaurant runs itself, usable now: from its menu
  /// when that has been read, otherwise from the list for the place.
  List<RestaurantDeal> dealsFor(String branchId) => _menus[branchId]?.deals ?? _deals[branchId] ?? const [];

  /// Read the restaurants' own offers for the chosen place
  /// (`GET /customer/deals`). A failed read keeps what is on screen.
  Future<void> refreshDeals() async {
    final point = _session.deliveryPoint;
    if (point == null || _disposed) return;
    final ask = ++_dealsAsk;

    final result = await _session.discovery.deals(lat: point.lat, lng: point.lng);

    // A newer question was asked meanwhile, or the customer moved.
    final now = _session.deliveryPoint;
    if (_disposed || ask != _dealsAsk || now == null || now.lat != point.lat || now.lng != point.lng) return;
    final deals = result.valueOrNull;
    if (deals == null) return;

    _deals.clear();
    for (final deal in deals) {
      (_deals[deal.branchId] ??= <RestaurantDeal>[]).add(deal);
    }
    notifyListeners();
  }

  bool get hasLocation => _session.hasDeliveryPoint;

  DiscoveryStatus get status => _session.discoveryStatus;

  ApiFailure? get failure => _session.discoveryFailure;

  /// True when the backend was asked and nobody delivers there. Distinct from
  /// a failure: "we could not load" and "nothing reaches you" are different
  /// answers and deserve different screens.
  bool get isOutsideCoverage => _session.isOutsideCoverage;

  /// The storefronts that serve the chosen location, promoted ones first.
  ///
  /// Promotion only reorders what the backend already said is serviceable; it
  /// cannot introduce a restaurant that cannot reach the customer.
  List<local.Restaurant> get restaurants {
    final assembled = _session.restaurants
        .map((r) => CatalogueAssembler.restaurant(r, menu: _menus[r.branchId], deals: _deals[r.branchId]))
        .toList();

    assembled.sort((a, b) {
      if (a.promoted != b.promoted) return a.promoted ? -1 : 1;
      // Then the ones that can actually take an order now.
      if (a.canOrder != b.canOrder) return a.canOrder ? -1 : 1;
      return a.name.compareTo(b.name);
    });

    return List.unmodifiable(assembled);
  }

  List<local.Restaurant> forTag(String tag) {
    // The restaurant's cuisine and tag codes and names, compared in plain
    // form (QA TL-024): "cafe" finds "Café", "late-night" finds "Late night".
    return restaurants
        .where((r) => SearchText.matches('${r.cuisine} ${r.tags.join(' ')}', tag))
        .toList(growable: false);
  }

  local.Restaurant? byBranchId(String branchId) {
    for (final restaurant in restaurants) {
      if (restaurant.branchId == branchId) return restaurant;
    }

    return null;
  }

  bool isLoadingMenu(String branchId) => _loading.contains(branchId);

  ApiFailure? menuFailure(String branchId) => _menuFailures[branchId];

  /// Whether this branch's menu was read recently enough to show as it is.
  bool isMenuFresh(String branchId) {
    final at = _menuReadAt[branchId];
    return _menus.containsKey(branchId) && at != null && clock().difference(at) < menuMaxAge;
  }

  /// The menu as last read, while a newer one is asked for.
  BranchMenu? cachedMenu(String branchId) => _menus[branchId];

  /// Load one branch's menu, or return what is already cached and fresh.
  ///
  /// [force] reads it again even when it is fresh (pull to refresh). While
  /// a stale menu is being read again the old one stays on screen; a failed
  /// read keeps it too, rather than emptying the page.
  Future<local.Restaurant?> loadMenu(String branchId, {bool force = false}) async {
    final point = _session.deliveryPoint;
    if (point == null) return null;

    if (!force && isMenuFresh(branchId)) return byBranchId(branchId);
    if (_loading.contains(branchId)) return byBranchId(branchId);

    _loading.add(branchId);
    _menuFailures.remove(branchId);

    /*
     * Announced after the current frame, not during it.
     *
     * A screen asks for its menu from initState, which runs inside build - and
     * telling a widget that is currently building that it needs to build again
     * throws. Everything after the await is already outside the frame, so only
     * this first notification needs deferring.
     */
    scheduleMicrotask(notifyListeners);

    final result = await _session.discovery.menu(
      branchId: branchId,
      lat: point.lat,
      lng: point.lng,
    );

    _loading.remove(branchId);

    // Asked for a point the customer has since left (audit CA-19): the
    // answer is about the wrong place, so it is dropped, not cached.
    final now = _session.deliveryPoint;
    if (now == null || now.lat != point.lat || now.lng != point.lng) {
      notifyListeners();
      return null;
    }

    result.fold(
      (menu) {
        _menus[branchId] = menu;
        _menuReadAt[branchId] = clock();
      },
      (failure) => _menuFailures[branchId] = failure,
    );

    notifyListeners();

    return byBranchId(branchId);
  }

  /// Whether the last read of this menu was refused because the branch does
  /// not reach the customer's address.
  bool isOutOfZone(String branchId) {
    final failure = _menuFailures[branchId];
    return failure != null &&
        (failure.code == ApiErrorCode.outsideDeliveryArea || failure.hint == 'out_of_coverage');
  }

  Future<void> refresh() => _session.refreshDiscovery();

  /// Read the restaurant list and every menu already opened again, keeping
  /// what is on screen meanwhile (customer app audit P0 item 2): on return
  /// to the app, on a pull to refresh, and before checkout.
  Future<void> refreshAll() async {
    if (_session.deliveryPoint == null) return;
    await Future.wait<Object?>([
      _session.refreshDiscovery(quiet: true),
      refreshDeals(),
      for (final branchId in _menus.keys.toList()) loadMenu(branchId, force: true),
    ]);
  }

  /// Read one branch again: the list (for its state) and its menu.
  Future<void> refreshBranch(String branchId) async {
    if (_session.deliveryPoint == null) return;
    await Future.wait<Object?>([
      _session.refreshDiscovery(quiet: true),
      loadMenu(branchId, force: true),
    ]);
  }
}
