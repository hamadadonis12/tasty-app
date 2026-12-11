import '../domain/models/order_models.dart';
import '../features/tracking/tracking_controller.dart';
import '../l10n/tr.dart';

/// Where the lock-screen card is shown: [LiveOrderNotification] on a phone,
/// a recording stand-in in tests.
abstract class LiveOrderSurface {
  Future<bool> requestPermission();

  Future<void> update({
    required String restaurantName,
    required String headline,
    required String etaWindow,
    required String driverName,
    required String driverVehicle,
    required double progress,
    required bool? onTime,
    bool alert = false,
  });

  Future<void> clear();
}

/// Somewhere else the order is shown: the iPhone's Live Activity, the home
/// screen widgets. Each receives what the card says, and is told when the
/// order ends.
abstract class LiveOrderMirror {
  /// Show [content]. True when this mirror now shows the order on the lock
  /// screen itself (an iPhone Live Activity), so the ordinary notification
  /// card would only repeat it.
  Future<bool> show(LiveOrderCardContent content);

  /// The order ended or the customer signed out. [last] is the final state,
  /// when the order ended rather than the customer leaving.
  Future<void> clear(String orderId, {LiveOrderCardContent? last});
}

/// What the card says about one order at one moment.
class LiveOrderCardContent {
  const LiveOrderCardContent({
    required this.orderId,
    this.reference = '',
    this.status = '',
    this.etaAt,
    required this.restaurantName,
    required this.headline,
    required this.etaWindow,
    required this.driverName,
    required this.progress,
    required this.onTime,
    required this.stage,
  });

  final String orderId;

  /// The order's reference, e.g. TL-1000.
  final String reference;

  /// The order's status as the backend names it ("picked_up").
  final String status;

  /// The backend's arrival estimate, when it gave one.
  final DateTime? etaAt;

  final String restaurantName;
  final String headline;
  final String etaWindow;
  final String driverName;
  final double progress;
  final bool? onTime;

  /// Changes when the order moves on; the card buzzes once per change.
  final String stage;

  /// What the iPhone's Live Activity and widgets show: the same fields, by
  /// the same names, as the Swift ContentState and the API's
  /// LiveActivities::contentState, so the app and the server agree.
  Map<String, Object?> toActivityState() => {
        'headline': headline,
        'status': status,
        'progress': progress,
        'etaEpoch': etaAt == null ? null : etaAt!.millisecondsSinceEpoch / 1000,
        'driverName': driverName.isEmpty ? null : driverName,
      };
}

/// The lock-screen order card, kept in step with the real order (CA-10).
///
/// It used to be set up and never updated. Now every time the app learns
/// something about the order - the tracking screen's regular check, a live
/// update (G-20), a push while the app is open - [show] is called with what
/// the backend said, and the card follows: the stage in the same words as the
/// tracking screen, the backend's arrival estimate, the driver's first name
/// once one is assigned. It buzzes once when the stage changes and is removed
/// as soon as the order is delivered or cancelled.
///
/// Nothing is made up: no estimate, driver or "on time" until the server
/// gives one.
class LiveOrderCard {
  LiveOrderCard({
    required LiveOrderSurface surface,
    DateTime Function()? clock,
    List<LiveOrderMirror> mirrors = const [],
  })  : _surface = surface,
        _clock = clock ?? DateTime.now,
        _mirrors = List.of(mirrors);

  /// The phone's own card. Silent until main.dart hands it the real
  /// notification, so tests that touch tracking never reach the plugin.
  static final LiveOrderCard instance = LiveOrderCard(surface: _SilentSurface());

  /// Installed by main.dart: [LiveOrderNotification.instance].
  static void useSurface(LiveOrderSurface surface) => instance._surface = surface;

  /// Installed by main.dart: the iPhone Live Activity and the home screen
  /// widgets.
  static void useMirrors(List<LiveOrderMirror> mirrors) => instance._mirrors = List.of(mirrors);

  LiveOrderSurface _surface;
  final DateTime Function() _clock;
  List<LiveOrderMirror> _mirrors;

  /// Every order the card currently shows somewhere, with its last stage.
  /// A customer may have a few orders on the way at once (HungerStation
  /// pass): each gets its own Live Activity; the phone's notification card
  /// shows one of them, the newest.
  final Map<String, String> _stages = <String, String>{};

  /// The order on the notification card, or null.
  String? _surfaceOrderId;
  bool _asked = false;

  /// The order on the notification card, or else the last one shown
  /// elsewhere; null when nothing is shown.
  String? get shownOrderId => _surfaceOrderId ?? (_stages.isEmpty ? null : _stages.keys.last);

  /// Every order shown, on the notification card or a Live Activity.
  Set<String> get shownOrderIds => _stages.keys.toSet();

  /// Bring the card up to date with [order] and its [tracking].
  ///
  /// A finished order removes its card. [primary] is the newest order on its
  /// way: the notification card always follows it; another order takes the
  /// notification card only when it shows nothing else.
  Future<void> show(CustomerOrder? order, OrderTracking? tracking, {bool primary = true}) async {
    if (order == null) return;

    final content = contentFor(order, tracking, now: _clock());

    if (content == null) {
      if (_stages.containsKey(order.id)) await clearOrder(order.id, last: finalContentFor(order, tracking));
      return;
    }

    // Asked once per run: the first time ever it is the order that gives the
    // prompt its context; after that the phone answers without asking.
    if (!_asked) {
      _asked = true;
      await _surface.requestPermission();
    }

    final alert = _stages[content.orderId] != content.stage;
    _stages[content.orderId] = content.stage;

    // The Live Activity and the widgets first. Where a Live Activity now
    // shows the order (an iPhone), the notification would only repeat it.
    var shownElsewhere = false;
    for (final mirror in _mirrors) {
      try {
        if (await mirror.show(content)) shownElsewhere = true;
      } catch (_) {
        // A mirror that fails must never stop the card.
      }
    }

    if (shownElsewhere) {
      if (_surfaceOrderId == content.orderId) {
        _surfaceOrderId = null;
        await _surface.clear();
      }
      return;
    }

    // One notification card: the newest order's.
    final onSurface = _surfaceOrderId;
    if (!primary && onSurface != null && onSurface != content.orderId) return;

    _surfaceOrderId = content.orderId;
    await _surface.update(
      restaurantName: content.restaurantName,
      headline: content.headline,
      etaWindow: content.etaWindow,
      driverName: content.driverName,
      driverVehicle: '',
      progress: content.progress,
      onTime: content.onTime,
      alert: alert,
    );
  }

  /// Remove the card: one order ended ([last] is how it ended), or, with no
  /// [last], the customer signed out and every order's card goes.
  Future<void> clear({LiveOrderCardContent? last}) async {
    if (last != null) return clearOrder(last.orderId, last: last);

    final ids = _stages.keys.toList();
    if (ids.isEmpty) return;
    _stages.clear();
    _surfaceOrderId = null;
    await _surface.clear();
    for (final id in ids) {
      await _clearMirrors(id, null);
    }
  }

  /// Remove one order's card, leaving the others' (HungerStation pass).
  Future<void> clearOrder(String orderId, {LiveOrderCardContent? last}) async {
    if (_stages.remove(orderId) == null) return;
    if (_surfaceOrderId == orderId) {
      _surfaceOrderId = null;
      await _surface.clear();
    }
    await _clearMirrors(orderId, last);
  }

  Future<void> _clearMirrors(String orderId, LiveOrderCardContent? last) async {
    for (final mirror in _mirrors) {
      try {
        await mirror.clear(orderId, last: last);
      } catch (_) {
        // As above: never in the way.
      }
    }
  }

  /// How a finished order's card ends: "Delivered" with a full bar, or
  /// "Cancelled". Null for an order that is not finished.
  static LiveOrderCardContent? finalContentFor(CustomerOrder order, OrderTracking? tracking) {
    final statuses = [order.status, tracking?.status];
    final status = statuses.contains('cancelled')
        ? 'cancelled'
        : statuses.contains('delivered')
            ? 'delivered'
            : null;
    if (status == null) return null;

    return LiveOrderCardContent(
      orderId: order.id,
      reference: order.reference,
      status: status,
      restaurantName: order.restaurant ?? tracking?.pickupRestaurant ?? tr('Your order'),
      headline: status == 'delivered' ? tr('Delivered') : tr('Cancelled'),
      etaWindow: '',
      driverName: '',
      progress: status == 'delivered' ? 1.0 : 0.0,
      onTime: null,
      stage: status,
    );
  }

  /// What the card says, or null when there is nothing left to follow.
  static LiveOrderCardContent? contentFor(CustomerOrder order, OrderTracking? tracking, {required DateTime now}) {
    final statuses = [order.status, tracking?.status];
    if (statuses.contains('delivered') || statuses.contains('cancelled')) return null;

    final status = order.status;
    final eta = tracking?.dropoffEtaAt;

    return LiveOrderCardContent(
      orderId: order.id,
      reference: order.reference,
      status: status,
      etaAt: eta,
      restaurantName: order.restaurant ?? tracking?.pickupRestaurant ?? tr('Your order'),
      headline: TrackingController.orderStatusLabel(order, tracking),
      etaWindow: eta == null ? '' : tr('Arriving around {arrivingAt}', {'arrivingAt': _time(eta.toLocal())}),
      driverName: tracking?.driverFirstName ?? '',
      progress: _progress(status, tracking?.stage),
      // Only with the backend's own estimate: on time until it has passed.
      onTime: eta == null ? null : !now.isAfter(eta.add(const Duration(minutes: 5))),
      stage: '$status/${tracking?.stage ?? ''}',
    );
  }

  /// How far along the journey, for the progress bar. Fixed steps by stage,
  /// never a timer.
  static double _progress(String status, String? stage) {
    switch (stage) {
      case 'arrived':
      case 'handover':
        return 0.95;
      case 'pickedUp':
      case 'toCustomer':
        return 0.8;
    }

    return switch (status) {
      'scheduled' => 0.05,
      'placed' => 0.1,
      'accepted' => 0.25,
      'preparing' => 0.4,
      'ready' => 0.55,
      'dispatched' => 0.65,
      'picked_up' => 0.8,
      _ => 0.1,
    };
  }

  static String _time(DateTime at) {
    final hour = at.hour.toString().padLeft(2, '0');
    final minute = at.minute.toString().padLeft(2, '0');
    return '$hour:$minute';
  }
}

class _SilentSurface implements LiveOrderSurface {
  @override
  Future<bool> requestPermission() async => false;

  @override
  Future<void> update({
    required String restaurantName,
    required String headline,
    required String etaWindow,
    required String driverName,
    required String driverVehicle,
    required double progress,
    required bool? onTime,
    bool alert = false,
  }) async {}

  @override
  Future<void> clear() async {}
}
