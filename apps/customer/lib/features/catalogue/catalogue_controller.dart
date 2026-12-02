import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/catalogue_models.dart';
import '../../models/restaurant.dart' as local;
import '../session/customer_session.dart';
import 'catalogue_assembler.dart';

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
  }

  final CustomerSession _session;

  final Map<String, BranchMenu> _menus = {};
  final Map<String, ApiFailure> _menuFailures = {};
  final Set<String> _loading = {};

  String? _lastPointKey;

  @override
  void dispose() {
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
      _menuFailures.clear();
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
        .map((r) => CatalogueAssembler.restaurant(r, menu: _menus[r.branchId]))
        .toList();

    assembled.sort((a, b) {
      if (a.promoted != b.promoted) return a.promoted ? -1 : 1;
      // Then the ones that can actually take an order now.
      if (a.orderable != b.orderable) return a.orderable ? -1 : 1;
      return a.name.compareTo(b.name);
    });

    return List.unmodifiable(assembled);
  }

  List<local.Restaurant> forTag(String tag) {
    final needle = tag.toLowerCase();

    return restaurants
        .where((r) => r.tags.contains(needle) || r.cuisine.toLowerCase().contains(needle))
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

  /// Load one branch's menu, or return what is already cached.
  Future<local.Restaurant?> loadMenu(String branchId) async {
    final point = _session.deliveryPoint;
    if (point == null) return null;

    if (_menus.containsKey(branchId)) return byBranchId(branchId);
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
      (menu) => _menus[branchId] = menu,
      (failure) => _menuFailures[branchId] = failure,
    );

    notifyListeners();

    return byBranchId(branchId);
  }

  Future<void> refresh() => _session.refreshDiscovery();
}
