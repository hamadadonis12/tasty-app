import 'dart:async';

import 'package:flutter/widgets.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../session/customer_session.dart';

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
  TrackingController({required CustomerSession session, bool observeLifecycle = true})
      : _session = session,
        _observeLifecycle = observeLifecycle {
    if (_observeLifecycle) WidgetsBinding.instance.addObserver(this);
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;
  final bool _observeLifecycle;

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

    // The delivery's own label when there is a delivery, the order's status
    // otherwise. Both are the backend's words.
    if (t?.stageLabel != null) return t!.stageLabel!;

    return switch (_order?.status) {
      'placed' => 'Sent to the restaurant',
      'accepted' => 'The restaurant is preparing your order',
      'preparing' => 'Being prepared',
      'ready' => 'Ready, waiting for a driver',
      'dispatched' => 'A driver is on the way to collect it',
      'picked_up' => 'On the way to you',
      'delivered' => 'Delivered',
      'cancelled' => 'Cancelled',
      _ => 'Following your order',
    };
  }

  /// Start following whatever order the session holds.
  ///
  /// Also the path back after a restart or a sign-in: the active order is
  /// restored from the backend rather than from anything kept on the device.
  Future<void> start({String? orderId}) async {
    if (orderId == null) {
      await _session.refreshActiveOrder();
      _order = _session.activeOrder;
    } else {
      final result = await _session.ordering.order(orderId);
      _order = result.valueOrNull ?? _order;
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

    result.fold(
      (tracking) {
        _tracking = tracking;
        _failure = null;
        _updatedAt = DateTime.now();

        // The order's own status can move without the delivery's stage
        // changing, so it is re-read rather than inferred.
        if (tracking.status != order.status) {
          _order = _session.activeOrder?.id == order.id ? _session.activeOrder : order;
          unawaited(_session.refreshActiveOrder());
        }

        if (isFinished || !tracking.isActive) _stopPolling();
      },
      (failure) {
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

  void _schedule() {
    _timer?.cancel();

    if (_disposed || _paused || isFinished || _order == null) return;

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
