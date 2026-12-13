import 'dart:async';

import 'package:flutter/widgets.dart';

import '../../api/api_error.dart';
import '../../domain/models/order_models.dart';
import '../session/customer_session.dart';
import '../../l10n/tr.dart';
import '../../services/customer_live_updates.dart';
import '../../services/live_order_card.dart';
import '../../services/analytics.dart';

/// Following a real order.
///
/// Every fact here arrives from the backend. Nothing advances a stage, moves a
/// marker, invents an ETA or names a driver - the previous screen did all four
/// on a local timer, which meant a customer could be told their food was
/// arriving while it sat on a counter. A tracking screen that guesses is worse
/// than one that says it does not know yet.
///
/// Polling follows the interval the server asks for, pauses while the app is
/// in the background, and stops for good once the order is finished. With
/// the live-update socket connected (G-20) it checks at once when the order
/// moves, and on its timer only every [liveSeconds] seconds as a safety net.
///
/// Every answer also updates the lock-screen card (CA-10), and a finished
/// order removes it.
class TrackingController extends ChangeNotifier with WidgetsBindingObserver {
  TrackingController({
    required CustomerSession session,
    bool observeLifecycle = true,
    this.onDelivered,
    this.onCancelled,
    CustomerLiveUpdates? live,
    LiveOrderCard? card,
  })  : _session = session,
        _observeLifecycle = observeLifecycle,
        _live = live,
        _card = card {
    if (_observeLifecycle) WidgetsBinding.instance.addObserver(this);
    _session.addListener(_onSessionChanged);
    _liveChanges = live?.orderChanges.listen(_onLiveChange);
  }

  final CustomerSession _session;
  final bool _observeLifecycle;

  /// The live-update socket, when the app has one (G-20).
  final CustomerLiveUpdates? _live;
  StreamSubscription<String?>? _liveChanges;

  /// The lock-screen card (CA-10), when this screen drives one.
  final LiveOrderCard? _card;

  /// How often the timer still checks while the live socket is connected.
  static const liveSeconds = 20;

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

  /// The backend's estimate, when it gave one: the delivery's, or before a
  /// driver is found the kitchen's prep time (close-out). No local
  /// arithmetic.
  DateTime? get arrivingAt => _tracking?.arrivalEtaAt;

  /// The last driver's first name seen for this order, kept after the
  /// delivery ends: the customer may still call back for a while
  /// (docs/ops/in-app-calls.md). Null when no driver was ever assigned.
  String? get lastDriverFirstName => _lastDriverFirstName;
  String? _lastDriverFirstName;

  /// When the current run of failed checks began (plan T7); null while the
  /// checks succeed.
  DateTime? get failingSince => _failingSince;
  DateTime? _failingSince;

  /// How many times the arrival window moved later while this screen watched
  /// (plan T3): after two, help is offered without being asked for.
  int get windowExtensions => _windowExtensions;
  int _windowExtensions = 0;
  DateTime? _latestWindowEnd;

  /// Why the driver could not hand it over (plan D2), from the latest
  /// answer; null when nothing went wrong.
  String? get deliveryFailureMessage => _tracking?.deliveryFailureMessage ?? _order?.deliveryFailureMessage;

  /// When the order ended, as the server recorded it, or when this screen
  /// learnt it did.
  DateTime? get finishedAt {
    if (!isFinished) return null;
    return _order?.deliveredAt ?? _tracking?.deliveredAt ?? _order?.cancelledAt ?? _settledAt;
  }

  DateTime? _settledAt;

  /// Calls between the customer and the driver are allowed while the
  /// delivery is under way and for this long after it was delivered or
  /// cancelled (the API's CALLS_WINDOW_MINUTES_AFTER). The app follows the
  /// server's [callsAllowedUntil] rather than counting it itself.
  static const callBackWindow = Duration(minutes: 30);

  /// The clock the time-based bits read: since when the checks failed, when
  /// the order ended, whether a call-back is still possible. A test moves
  /// it on; everything else leaves it alone.
  static DateTime Function() now = DateTime.now;

  /// Until when the server lets the customer call the order's driver
  /// (calls_allowed_until, docs/ops/in-app-calls.md), from the latest answer.
  /// Null when there is nobody to call.
  DateTime? get callsAllowedUntil => _tracking?.callsAllowedUntil ?? _order?.callsAllowedUntil;

  /// Whether the customer can still call the driver: while one carries the
  /// order, and after the end until [callsAllowedUntil], which the server
  /// sends only when the order had a driver. It works after the app was
  /// closed too, when no driver was seen on this screen. The server still
  /// decides each call; this only keeps the button while it would say yes.
  bool canCallDriverAt(DateTime now) {
    if (!isFinished) return _lastDriverFirstName != null && driverFirstName != null;
    final until = callsAllowedUntil;
    return until != null && now.isBefore(until);
  }

  void _noteWindow(CustomerOrder? order) {
    final end = order?.arrival?.to;
    if (end == null) return;
    final latest = _latestWindowEnd;
    if (latest != null && end.isAfter(latest)) _windowExtensions++;
    if (latest == null || end.isAfter(latest)) _latestWindowEnd = end;
  }

  String get statusLabel => orderStatusLabel(_order, _tracking);

  /// The order's state in one sentence: the tracking headline, the Home
  /// card (ActiveOrderCard.sentence) and the lock-screen card (CA-10) all
  /// use this, so no two places word the same stage apart (plan T3).
  ///
  /// Once a driver has the order, the delivery's own label from the server
  /// is used ("Your driver is at the restaurant", "Your driver has arrived");
  /// before that, and where only the order is known, the order's status.
  /// The two agree on the stages both can see.
  static String orderStatusLabel(CustomerOrder? order, OrderTracking? t) {
    // A finished order says so (audit NF-088): a cancelled order whose
    // delivery was still moving used to keep showing "Heading to you".
    final known = [t?.status, order?.status];
    final orderStatus = known.contains('cancelled')
        ? 'cancelled'
        : known.contains('delivered')
            ? 'delivered'
            : order?.status ?? t?.status;
    final finished = orderStatus == 'delivered' || orderStatus == 'cancelled';

    // Mobile money not paid yet: the restaurant has not got it, so it is
    // not "sent to the restaurant" (customer app audit P0 item 6).
    if (!finished && order != null && (order.canPayNow || (order.awaitingPayment && order.status != 'cancelled'))) {
      return tr('Waiting for payment');
    }

    if (!finished && t?.stageLabel != null) return t!.stageLabel!;

    // The restaurant by name when it is known; the sentences without a name
    // otherwise (never "Waiting for The restaurant ...").
    final restaurant = (order?.restaurant ?? '').trim();
    final named = restaurant.isNotEmpty;
    final pickup = order?.isPickup ?? false;

    return switch (orderStatus) {
      // Ordered for later: the restaurant gets it in time (G-124).
      'scheduled' => tr('Scheduled'),
      'placed' when named => tr('Waiting for {restaurant} to accept your order', {'restaurant': restaurant}),
      'placed' => tr('Sent to the restaurant'),
      // Accepted is not yet "preparing": the restaurant portal still says
      // "Accepted" then (staging report P9).
      'accepted' when named => tr('{restaurant} has accepted your order', {'restaurant': restaurant}),
      'accepted' => tr('The restaurant has accepted your order'),
      'preparing' when named => tr('{restaurant} is preparing your order', {'restaurant': restaurant}),
      'preparing' => tr('The restaurant is preparing your order'),
      'ready' when pickup && named => tr('Your order is ready to collect at {restaurant}', {'restaurant': restaurant}),
      'ready' when pickup => tr('Ready to collect'),
      'ready' => tr('Your order is ready for its driver'),
      // The server's words for these stages (DeliveryStage::customerLabel).
      'dispatched' => tr('A driver is on the way to the restaurant'),
      'picked_up' => tr('Your order is on its way'),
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

    _noteWindow(_order);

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
        final previous = _tracking;
        _tracking = tracking;
        _failure = null;
        _failingSince = null;
        _updatedAt = DateTime.now();
        if (tracking.driverFirstName != null) _lastDriverFirstName = tracking.driverFirstName;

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
        } else if (previous != null && previous.dropoffEtaAt != tracking.dropoffEtaAt) {
          /*
           * The estimate moved: the order carries the window the server
           * works out from it (plan T3), so it is read again. Only then -
           * the estimate changes at a handful of moments, not every poll.
           */
          final fresh = await _session.ordering.order(order.id);
          final updated = fresh.valueOrNull;
          if (updated != null) _order = updated;
        }
        _noteWindow(_order);

        if (isFinished || !tracking.isActive) {
          // Only after the final state is stored. Stopping first would leave
          // whatever the last poll happened to contain on screen for good.
          _stopPolling();
          await _settle();
        }

        // The lock-screen card says what this screen says (CA-10); a
        // finished order takes it away.
        // With a few orders on the way, the notification card stays on the
        // newest; this order keeps its own Live Activity either way.
        final newest = _session.activeOrder;
        await _card?.show(_order, tracking, primary: newest == null || newest.id == _order?.id);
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
        _failingSince ??= TrackingController.now();
      },
    );

    notifyListeners();
  }

  /// Everything that happens once, when an order is finished.
  Future<void> _settle() async {
    if (_settled) return;
    _settled = true;
    _settledAt ??= TrackingController.now();

    final status = _order?.status;

    // Delivered earns points; cancelled does not. The server decides which,
    // and these only re-read what it decided.
    if (status == 'delivered') {
      Analytics.instance.trackOnce(AnalyticsEvent.orderDelivered, _order!.id, {'order_id': _order!.id});
      await onDelivered?.call();
    } else if (status == 'cancelled') {
      await onCancelled?.call();
    }
  }

  void _schedule() {
    _timer?.cancel();

    if (_disposed || _paused || isFinished || _settled || _order == null) return;

    var seconds = _tracking?.pollAfterSeconds ?? 5;

    // The live socket says when the order moves; the timer is the safety net.
    if ((_live?.connected ?? false) && seconds < liveSeconds) seconds = liveSeconds;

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

  /// The live-update server says an order moved (G-20): check now rather
  /// than at the next interval. An event naming another order is ignored.
  void _onLiveChange(String? orderId) {
    final order = _order;
    if (order == null || _disposed || _paused || isFinished || _settled) return;
    if (orderId != null && orderId != order.id) return;

    unawaited(refresh().then((_) => _schedule()));
  }

  /// The customer signed out, or their token stopped working.
  void _onSessionChanged() {
    if (!_session.isAuthenticated && _order != null) {
      _stopPolling();
      _order = null;
      _tracking = null;
      unawaited(_card?.clear());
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
    unawaited(refresh().then((_) => _schedule()));
  }

  @override
  void dispose() {
    _disposed = true;
    _stopPolling();
    unawaited(_liveChanges?.cancel());
    _session.removeListener(_onSessionChanged);
    if (_observeLifecycle) WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }
}
