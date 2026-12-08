import 'dart:async';

import 'package:flutter/widgets.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../session/customer_session.dart';
import '../../l10n/tr.dart';

/// Following a real order.
///
/// Every fact here arrives from the backend. Nothing advances a stage, moves a
/// marker, invents an ETA or names a driver - the previous screen did all four
/// on a local timer, which meant a customer could be told their food was
/// arriving while it sat on a counter. A tracking screen that guesses is worse
/// than one that says it does not know yet.
///
/// Polling follows the interval the server asks for, pauses while the app is
/// in the background, and stops for good once the order is finished.
class TrackingController extends ChangeNotifier with WidgetsBindingObserver {
  TrackingController({
    required CustomerSession session,
    bool observeLifecycle = true,
    this.onDelivered,
    this.onCancelled,
  })  : _session = session,
        _observeLifecycle = observeLifecycle {
    if (_observeLifecycle) WidgetsBinding.instance.addObserver(this);
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;
  final bool _observeLifecycle;

  /// Called once the backend confirms the order was delivered.
  ///
  /// Points are awarded by the server on delivery, and the order moves out of
  /// "on its way" - so both the ledger and the history need re-reading. The
  /// app does not decide that a delivery happened; it is told.
  final Future<void> Function()? onDelivered;

  /// Called once the backend confirms the order was cancelled.
  ///
  /// History changes; points do not. A cancelled order must not earn
  /// anything, which is why this is a separate hook rather than one
  /// "it finished" callback that refreshes both.
  final Future<void> Function()? onCancelled;

  /// True once a terminal state has been stored, so nothing restarts.
  bool _settled = false;

  CustomerOrder? _order;
  OrderTracking? _tracking;
  ApiFailure? _failure;
  DateTime? _updatedAt;
  Timer? _timer;
  bool _loading = false;
  bool _paused = false;
  bool _disposed = false;

  /// The order being followed, from the backend.
  CustomerOrder? get order => _order;

  /// Its latest state, or null until the first answer arrives.
  OrderTracking? get tracking => _tracking;

  /// The last failure. Kept alongside the last good state rather than
  /// replacing it: a dropped request means we do not know what changed, not
  /// that everything we knew is wrong.
  ApiFailure? get failure => _failure;

  /// When the backend last told us something. Shown, because a customer
  /// watching a map deserves to know how old it is.
  DateTime? get updatedAt => _updatedAt;

  bool get isLoading => _loading;

  bool get isPolling => _timer != null;

  bool get hasOrder => _order != null;

  /// Whether a handover code may still be shown.
  ///
  /// False once the order is finished: the code opened a delivery that has
  /// already happened, and leaving it on screen invites somebody to read out a
  /// number that no longer means anything.
  bool get handoverCodeIsValid {
    if (isFinished) return false;

    final stage = _tracking?.stage;

    return stage != null &&
        const ['pickedUp', 'toCustomer', 'arrived', 'handover'].contains(stage);
  }

  /// True once the order is finished, however it ended.
  bool get isFinished {
    final order = _order;
    if (order == null) return false;

    return order.status == 'delivered' || order.status == 'cancelled';
  }

  /// The driver's position, only while the backend is sending one.
  ///
  /// Null the moment it stops - a marker left behind on a map is a claim that
  /// somebody is still standing there.
  ({double lat, double lng, DateTime? at})? get driverPosition {
    final t = _tracking;

    if (t == null || !t.hasDriverPosition) return null;

    return (lat: t.driverLat!, lng: t.driverLng!, at: t.driverLocationAt);
  }

  /// The driver's first name while one is assigned, and null afterwards.
  String? get driverFirstName => _tracking?.driverFirstName;

  String? get driverVehicleType => _tracking?.driverVehicleType;

  /// A proxy number when a provider supplies one. Never the driver's own.
  String? get driverContact => _tracking?.driverContact;

  /// The backend's estimate, when it gave one. No local arithmetic.
  DateTime? get arrivingAt => _tracking?.dropoffEtaAt;

  String get statusLabel {
    final t = _tracking;

    // A finished order says so (audit NF-088): a cancelled order whose
    // delivery was still moving used to keep showing "Heading to you".
    final known = [t?.status, _order?.status];
    final orderStatus = known.contains('cancelled')
        ? 'cancelled'
        : known.contains('delivered')
            ? 'delivered'
            : _order?.status ?? t?.status;
    final finished = orderStatus == 'delivered' || orderStatus == 'cancelled';

    // Otherwise the delivery's own label when there is a delivery, the
    // order's status if not. Both are the backend's words.
    if (!finished && t?.stageLabel != null) return t!.stageLabel!;

    return switch (orderStatus) {
      // Ordered for later: the restaurant gets it in time (G-124).
      'scheduled' => tr('Scheduled'),
      'placed' => tr('Sent to the restaurant'),
      'accepted' => tr('The restaurant is preparing your order'),
      'preparing' => tr('Being prepared'),
      'ready' => tr('Ready, waiting for a driver'),
      'dispatched' => tr('A driver is on the way to collect it'),
      'picked_up' => tr('On the way to you'),
      'delivered' => tr('Delivered'),
      'cancelled' => tr('Cancelled'),
      _ => tr('Following your order'),
    };
  }

  /// Start following whatever order the session holds.
  ///
  /// Also the path back after a restart or a sign-in: the active order is
  /// restored from the backend rather than from anything kept on the device.
  Future<void> start({String? orderId}) async {
    _settled = false;

    if (orderId == null) {
      await _session.refreshActiveOrder();
      _order = _session.activeOrder;
      if (_order == null) _failure = _session.activeOrderFailure;
    } else {
      final result = await _session.ordering.order(orderId);
      _order = result.valueOrNull ?? _order;
      if (_order == null) _failure = result.failureOrNull;
    }

    if (_order == null) {
      _stopPolling();
      notifyListeners();
      return;
    }

    // Immediately, then on the server's own schedule.
    await refresh();
    _schedule();
  }

  Future<void> refresh() async {
    final order = _order;
    if (order == null || _disposed || _loading) return;

    _loading = true;
    notifyListeners();

    final result = await _session.ordering.tracking(order.id);

    _loading = false;

    await result.fold(
      (tracking) async {
        _tracking = tracking;
        _failure = null;
        _updatedAt = DateTime.now();

        /*
         * The order is re-read by id, and awaited.
         *
         * Its status can move without the delivery's stage changing, and the
         * active-order endpoint is the wrong place to look for it: by the time
         * an order is delivered it is no longer active, so that call returns
         * null and would leave this screen showing a stale "on the way"
         * beside a finished delivery. Asking for the order itself is the only
         * way to get the state it actually ended in.
         */
        if (tracking.status != order.status) {
          final fresh = await _session.ordering.order(order.id);
          final updated = fresh.valueOrNull;

          if (updated != null) _order = updated;

          // Home reads the active order, which is correctly null now - but
          // this screen keeps the finished one it is displaying.
          await _session.refreshActiveOrder();
        }

        if (isFinished || !tracking.isActive) {
          // Only after the final state is stored. Stopping first would leave
          // whatever the last poll happened to contain on screen for good.
          _stopPolling();
          await _settle();
        }
      },
      (failure) async {
        /*
         * Keep the last thing the backend actually said.
         *
         * A failed poll is silence, not news. Clearing the state would make a
         * driver vanish off the map because a request timed out, and
         * substituting anything would be inventing movement.
         */
        _failure = failure;
      },
    );

    notifyListeners();
  }

  /// Everything that happens once, when an order is finished.
  Future<void> _settle() async {
    if (_settled) return;
    _settled = true;

    final status = _order?.status;

    // Delivered earns points; cancelled does not. The server decides which,
    // and these only re-read what it decided.
    if (status == 'delivered') {
      await onDelivered?.call();
    } else if (status == 'cancelled') {
      await onCancelled?.call();
    }
  }

  void _schedule() {
    _timer?.cancel();

    if (_disposed || _paused || isFinished || _settled || _order == null) return;

    final seconds = _tracking?.pollAfterSeconds ?? 5;

    // The server decides the cadence; three clients inventing their own is how
    // one of them ends up hammering it.
    _timer = Timer(Duration(seconds: seconds < 2 ? 2 : seconds), () async {
      await refresh();
      _schedule();
    });
  }

  void _stopPolling() {
    _timer?.cancel();
    _timer = null;
  }

  /// The customer signed out, or their token stopped working.
  void _onSessionChanged() {
    if (!_session.isAuthenticated && _order != null) {
      _stopPolling();
      _order = null;
      _tracking = null;
      notifyListeners();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final paused = state != AppLifecycleState.resumed;

    if (paused == _paused) return;

    _paused = paused;

    if (_paused) {
      // Nothing is watching. Polling a map nobody can see spends a
      // customer's battery and their data.
      _stopPolling();
      return;
    }

    /*
     * A finished order is finished.
     *
     * Coming back to the app must not restart polling for something that has
     * already been delivered or cancelled - there is nothing left to learn,
     * and the screen is showing the state it ended in.
     */
    if (isFinished || _settled) return;

    // Back in the foreground: whatever happened while away is news, so ask
    // immediately rather than waiting out the interval.
    refresh().then((_) => _schedule());
  }

  @override
  void dispose() {
    _disposed = true;
    _stopPolling();
    _session.removeListener(_onSessionChanged);
    if (_observeLifecycle) WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }
}
