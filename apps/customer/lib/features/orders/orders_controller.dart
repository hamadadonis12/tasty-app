import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../session/customer_session.dart';

/// The customer's order history, from the backend.
///
/// Each row is the snapshot the server took when the order was placed, which
/// is why a restaurant renaming a dish or putting its prices up next month
/// cannot rewrite what somebody was charged last week. The screen renders that
/// snapshot rather than joining back to the live menu.
///
/// A guest has no history at all - not an empty list that looks like a lapsed
/// account, and certainly not the seeded orders the app used to ship.
class OrdersController extends ChangeNotifier {
  OrdersController({required CustomerSession session}) : _session = session {
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;

  @override
  void dispose() {
    _session.removeListener(_onSessionChanged);
    super.dispose();
  }

  /// Nothing of the previous customer's orders survives a sign-out or an
  /// account switch on the same phone (audit CA-09). Help's "last order"
  /// reads this list, so it is cleared with it.
  void _onSessionChanged() {
    if (isGuest && (_orders.isNotEmpty || _total != null || _failure != null)) {
      _orders.clear();
      _total = null;
      _page = 0;
      _failure = null;
      notifyListeners();
    }
  }

  final List<CustomerOrder> _orders = [];
  ApiFailure? _failure;
  bool _loading = false;
  int _page = 0;
  int? _total;

  List<CustomerOrder> get orders => List.unmodifiable(_orders);

  ApiFailure? get failure => _failure;

  bool get isLoading => _loading;

  bool get isGuest => !_session.isAuthenticated;

  /// How many orders the customer has in all, once the backend has said.
  int? get total => _total;

  bool get hasMore => _total != null && _orders.length < _total!;

  /// Orders still to come, newest first: on their way, and ordered for
  /// later and not yet sent (TL-037). A scheduled order used to be listed
  /// under "Past orders" before it had even been cooked.
  List<CustomerOrder> get active => _orders.where(isOpen).toList();

  /// Orders that are done, however they ended.
  List<CustomerOrder> get past => _orders.where((o) => !isOpen(o)).toList();

  /// Not finished: on its way, or waiting for its time.
  static bool isOpen(CustomerOrder o) =>
      o.isActive || (o.isScheduled && o.status != 'cancelled' && o.status != 'delivered');

  Future<void> load({bool reset = true}) async {
    if (isGuest) {
      _orders.clear();
      _total = null;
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

    final result = await _session.ordering.history(page: _page + 1);

    _loading = false;

    result.fold(
      (page) {
        if (reset) _orders.clear();

        // De-duplicated by id: a page boundary that shifts because an order
        // was placed mid-scroll must not show the same receipt twice.
        for (final order in page.items) {
          if (!_orders.any((existing) => existing.id == order.id)) {
            _orders.add(order);
          }
        }

        _page = page.page;
        _total = page.total;
      },
      (failure) => _failure = failure,
    );

    notifyListeners();
  }

  Future<void> loadMore() async {
    if (!hasMore || _loading) return;
    await load(reset: false);
  }

  /// The full receipt for one order.
  ///
  /// Fetched rather than taken from the list, because the list carries a
  /// summary - and a receipt that silently omitted a line would be worse than
  /// one that took a moment to load.
  Future<CustomerOrder?> receipt(String orderId) async {
    final result = await _session.ordering.order(orderId);

    return result.fold(
      (order) {
        final index = _orders.indexWhere((existing) => existing.id == order.id);
        if (index == -1) {
          _orders.insert(0, order);
        } else {
          _orders[index] = order;
        }

        notifyListeners();
        return order;
      },
      (failure) {
        _failure = failure;
        notifyListeners();
        return null;
      },
    );
  }
}
