import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../session/customer_session.dart';

/// Points, and the ledger that explains them.
///
/// The balance is whatever the backend says it is. Nothing here awards a
/// point, spends one, or reaches a tier: the app used to add points at
/// checkout, which meant a balance could disagree with the entries that were
/// supposed to account for it - and an order cancelled afterwards left the
/// points behind.
///
/// Points are earned when the backend confirms a delivery, which is why this
/// refreshes after one rather than counting anything itself.
class RewardsController extends ChangeNotifier {
  RewardsController({required CustomerSession session}) : _session = session {
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;

  LoyaltyBalance? _balance;
  final List<LoyaltyEntry> _entries = [];
  ApiFailure? _failure;
  bool _loading = false;
  int _page = 0;
  int? _total;

  @override
  void dispose() {
    _session.removeListener(_onSessionChanged);
    super.dispose();
  }

  /// Null for a guest, and null before the first answer.
  ///
  /// Deliberately not zero: a zero shown to somebody who has never signed in
  /// reads as an account that lost its points.
  LoyaltyBalance? get balance => _balance;

  List<LoyaltyEntry> get entries => List.unmodifiable(_entries);

  ApiFailure? get failure => _failure;

  bool get isLoading => _loading;

  bool get isGuest => !_session.isAuthenticated;

  bool get hasMore => _total != null && _entries.length < _total!;

  void _onSessionChanged() {
    if (isGuest && (_balance != null || _entries.isNotEmpty)) {
      // Nothing of the previous customer's balance survives a sign-out.
      _balance = null;
      _entries.clear();
      _total = null;
      notifyListeners();
    }
  }

  Future<void> load({bool reset = true}) async {
    if (isGuest) {
      _balance = null;
      _entries.clear();
      scheduleMicrotask(notifyListeners);
      return;
    }

    if (_loading) return;

    if (reset) {
      _page = 0;
      _total = null;
    }

    _loading = true;
    _failure = null;

    /*
     * Announced after the current frame, not during it.
     *
     * The screen asks for this from initState, which runs inside build - and
     * telling a widget that is currently building that it needs to build again
     * throws. Everything after the await is already outside the frame, so only
     * this first notification needs deferring.
     */
    scheduleMicrotask(notifyListeners);

    final balance = await _session.loyalty.balance();
    final ledger = await _session.loyalty.ledger(page: _page + 1);

    _loading = false;

    balance.fold((value) => _balance = value, (failure) => _failure = failure);

    ledger.fold(
      (page) {
        if (reset) _entries.clear();

        for (final entry in page.items) {
          if (!_entries.any((existing) => existing.id == entry.id)) {
            _entries.add(entry);
          }
        }

        _page = page.page;
        _total = page.total;
      },
      (failure) => _failure ??= failure,
    );

    notifyListeners();
  }

  Future<void> loadMore() async {
    if (!hasMore || _loading) return;
    await load(reset: false);
  }

  /// Called once the backend has confirmed a delivery.
  ///
  /// The points arrive because the server awarded them, not because the app
  /// decided a delivery had happened.
  Future<void> refreshAfterDelivery() => load();
}
