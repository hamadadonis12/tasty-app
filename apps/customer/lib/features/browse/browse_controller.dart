import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../data/api_browse_repository.dart';
import '../../domain/models/browse_models.dart';
import '../../domain/models/catalogue_models.dart';
import '../../models/restaurant.dart';
import '../catalogue/catalogue_assembler.dart';
import '../catalogue/catalogue_controller.dart';
import '../session/customer_session.dart';

/// The Offers list and "Your usual" (customer app "Deals" and personal
/// Home), kept between screens.
///
/// Shown at once from what the app already has, then read again: the
/// restaurant list already carries each restaurant's codes and fee, so the
/// Offers screen and the Home row are never blank while the server's own
/// ranking (`GET /customer/offers`) is asked for. "Your usual" keeps its
/// last answer on screen while it is read again.
class BrowseController extends ChangeNotifier {
  BrowseController({
    required CustomerSession session,
    required CatalogueController catalogue,
    BrowseRepository? repository,
  })  : _session = session,
        _catalogue = catalogue,
        _repository = repository {
    _session.addListener(_onSession);
    _pointKey = _currentPointKey;
    _signedIn = _session.isAuthenticated;
  }

  final CustomerSession _session;
  final CatalogueController _catalogue;
  final BrowseRepository? _repository;

  @override
  void dispose() {
    _session.removeListener(_onSession);
    super.dispose();
  }

  String? _pointKey;
  bool _signedIn = false;

  String? get _currentPointKey {
    final point = _session.deliveryPoint;
    return point == null ? null : '${point.lat},${point.lng}';
  }

  /// A new place drops the offers read for the old one; signing out drops
  /// "Your usual", which belonged to the account.
  void _onSession() {
    var changed = false;
    final key = _currentPointKey;
    if (key != _pointKey) {
      _pointKey = key;
      _offerRows = null;
      _offersFailure = null;
      changed = true;
    }
    if (_signedIn != _session.isAuthenticated) {
      _signedIn = _session.isAuthenticated;
      _usual = const [];
      _usualReadAt = null;
      _usualFailure = null;
      changed = true;
    }
    if (changed) notifyListeners();
  }

  // --- Offers ----------------------------------------------------------------

  List<ServiceableRestaurant>? _offerRows;
  bool _offersLoading = false;
  ApiFailure? _offersFailure;

  bool get offersLoading => _offersLoading;
  ApiFailure? get offersFailure => _offersFailure;

  /// Restaurants with a deal on, best first.
  ///
  /// The server's list once it has answered for this place; until then
  /// (and without the endpoint) the restaurant list on screen. Either way
  /// with the restaurants' own offers (close-out): the server's list knows
  /// advertised codes, free delivery and promotions, so a restaurant whose
  /// only deal is one of its own joins from the restaurant list, and all are
  /// ranked together by the same rule.
  List<Restaurant> get offers {
    final rows = _offerRows;
    if (rows == null) return rankDeals(_catalogue.restaurants);
    final listed = [
      for (final row in rows)
        // The menu if it is already here, so the restaurant page opens full.
        CatalogueAssembler.restaurant(
          row,
          menu: _catalogue.cachedMenu(row.branchId),
          deals: _catalogue.dealsFor(row.branchId),
        ),
    ];
    final seen = {for (final r in listed) r.branchId};
    return rankDeals([
      ...listed,
      for (final r in _catalogue.restaurants)
        if (r.deals.isNotEmpty && !seen.contains(r.branchId)) r,
    ]);
  }

  /// Read the Offers list for the chosen place. What is on screen stays
  /// while it loads, and a failed read keeps it.
  Future<void> refreshOffers() async {
    final repository = _repository;
    final point = _session.deliveryPoint;
    if (repository == null || point == null || _offersLoading) return;

    final key = _currentPointKey;
    _offersLoading = true;
    _offersFailure = null;
    scheduleMicrotask(notifyListeners);

    final result = await repository.offers(lat: point.lat, lng: point.lng);
    _offersLoading = false;

    // Asked for a place the customer has since left: dropped.
    if (key != _currentPointKey) {
      notifyListeners();
      return;
    }
    result.fold(
      (rows) => _offerRows = rows,
      (failure) => _offersFailure = failure,
    );
    notifyListeners();
  }

  /// The deals among [restaurants], best first: the biggest saving, then
  /// free delivery, then the promoted ones, then those taking orders now -
  /// the same order as `GET /customer/offers`.
  static List<Restaurant> rankDeals(List<Restaurant> restaurants) {
    // The best of its codes and its own offers.
    int saving(Restaurant r) => [
          for (final offer in r.offers) offer.savingBps,
          for (final deal in r.deals) deal.savingBps,
          0,
        ].reduce((a, b) => a > b ? a : b);
    int flag(bool value) => value ? 1 : 0;
    bool free(Restaurant r) => r.freeDelivery || r.deals.any((deal) => deal.isFreeDelivery);

    final deals = restaurants.where((r) => r.hasDeal).toList();
    deals.sort((a, b) {
      final bySaving = saving(b).compareTo(saving(a));
      if (bySaving != 0) return bySaving;
      final byFree = flag(free(b)).compareTo(flag(free(a)));
      if (byFree != 0) return byFree;
      final byPromoted = flag(b.promoted).compareTo(flag(a.promoted));
      if (byPromoted != 0) return byPromoted;
      final byOpen = flag(b.canOrder).compareTo(flag(a.canOrder));
      if (byOpen != 0) return byOpen;
      return a.name.compareTo(b.name);
    });
    return deals;
  }

  // --- Your usual ------------------------------------------------------------

  List<UsualDish> _usual = const [];
  DateTime? _usualReadAt;
  bool _usualLoading = false;
  ApiFailure? _usualFailure;

  /// How long "Your usual" is trusted before Home reads it again.
  static const usualMaxAge = Duration(minutes: 10);

  /// The clock, replaceable in tests.
  @visibleForTesting
  DateTime Function() clock = DateTime.now;

  List<UsualDish> get usual => List.unmodifiable(_usual);
  bool get usualLoading => _usualLoading;
  ApiFailure? get usualFailure => _usualFailure;

  /// Whether "Your usual" has been read at all for this account.
  bool get usualLoaded => _usualReadAt != null;

  /// Read "Your usual" again when it is older than [usualMaxAge], or always
  /// with [force] (pull to refresh, an order just delivered).
  Future<void> refreshUsual({bool force = false}) async {
    final repository = _repository;
    if (repository == null || !_session.isAuthenticated || _usualLoading) return;
    final readAt = _usualReadAt;
    if (!force && readAt != null && clock().difference(readAt) < usualMaxAge) return;

    _usualLoading = true;
    scheduleMicrotask(notifyListeners);

    final result = await repository.usualDishes();
    _usualLoading = false;

    // Signed out meanwhile: the answer belonged to the account.
    if (!_session.isAuthenticated) {
      notifyListeners();
      return;
    }
    result.fold(
      (dishes) {
        _usual = dishes;
        _usualReadAt = clock();
        _usualFailure = null;
      },
      (failure) => _usualFailure = failure,
    );
    notifyListeners();
  }
}
