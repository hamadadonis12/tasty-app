import '../domain/models/order_models.dart';
import '../features/checkout/menu_bridge.dart';
import '../features/orders/active_order_card.dart';
import '../features/tracking/tracking_controller.dart';
import '../l10n/tr.dart';
import '../widgets/tasty_brand_logos.dart';
import '../features/catalogue/city_clock.dart';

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
    LiveOrderCardContent? content,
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
    required this.onTime,
    required this.stage,
    this.sentence = '',
    this.step = 0,
    this.stepFraction = 0,
    this.etaFrom,
    this.etaTo,
    this.vehicleModel = '',
    this.plate = '',
    this.driverAvatar,
    this.logoAsset,
    this.logoUrl,
  });

  final String orderId;

  /// The order's reference, e.g. TL-1000.
  final String reference;

  /// The order's status as the backend names it ("picked_up").
  final String status;

  /// The backend's arrival estimate, when it gave one.
  final DateTime? etaAt;

  final String restaurantName;

  /// The tracking screen's words for the stage (the notification's title).
  final String headline;

  /// "12:40 – 12:55", or empty without an estimate.
  final String etaWindow;
  final String driverName;

  /// True "On time", false "Running late", null when the server gave no
  /// estimate.
  final bool? onTime;

  /// Changes when the order moves on; the card buzzes once per change.
  final String stage;

  /// The order card's sentence ("Burger Lab is preparing your order"), shown
  /// on the Live Activity and the widgets. Empty: [headline] is used.
  final String sentence;

  /// The three-part progress bar: which part (0, 1, 2) and how much of it
  /// is filled (0...1). See [LiveOrderCard.stepFor].
  final int step;
  final double stepFraction;

  /// The arrival window, the same two times as the order card.
  final DateTime? etaFrom;
  final DateTime? etaTo;

  /// The driver's vehicle, once one is assigned and on file.
  final String vehicleModel;
  final String plate;

  /// A driver photo's file key; null while drivers have none to show.
  final String? driverAvatar;

  /// The restaurant's logo bundled with the app ("assets/logos/burger-lab.png"),
  /// or null. The native side copies it where the Live Activity and the
  /// widgets can read it.
  final String? logoAsset;

  /// The restaurant's own logo on the server (https), or null. The iPhone's
  /// Live Activity downloads it when the card starts (CardLogoStore) and
  /// falls back to [logoAsset] when it cannot.
  final String? logoUrl;

  /// The whole journey as one number, 0...1, for a plain progress bar.
  double get progress => ((step + stepFraction) / 3).clamp(0.0, 1.0);

  /// Opens the app on this order (lib/services/order_deep_link.dart).
  String get deepLink => 'tastylife://open/order/$orderId';

  static double? _epoch(DateTime? at) => at == null ? null : at.millisecondsSinceEpoch / 1000;

  static String? _orNull(String value) => value.trim().isEmpty ? null : value.trim();

  /// What the iPhone's Live Activity and the widgets show: the same fields,
  /// by the same names and in the same order, as the Swift ContentState and
  /// the API's LiveActivities::contentState, so the app and the server agree
  /// (test/native_order_card_test.dart checks the names).
  Map<String, Object?> toActivityState() => {
        'restaurant': restaurantName,
        'headline': sentence.isEmpty ? headline : sentence,
        'status': status,
        'step': step,
        'stepFraction': stepFraction,
        'etaFrom': _epoch(etaFrom),
        'etaTo': _epoch(etaTo),
        'onTime': onTime,
        'driverName': _orNull(driverName),
        'vehicleModel': _orNull(vehicleModel),
        'plate': _orNull(plate),
        'driverAvatar': driverAvatar,
        'reference': reference,
        'deepLink': deepLink,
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
      content: content,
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
      sentence: status == 'delivered' ? tr('Delivered') : tr('Cancelled'),
      etaWindow: '',
      driverName: '',
      step: status == 'delivered' ? 2 : 0,
      stepFraction: status == 'delivered' ? 1.0 : 0.0,
      onTime: null,
      stage: status,
      logoAsset: logoFor(order),
      logoUrl: order.restaurantLogoUrl,
    );
  }

  /// What the card says, or null when there is nothing left to follow.
  static LiveOrderCardContent? contentFor(CustomerOrder order, OrderTracking? tracking, {required DateTime now}) {
    final statuses = [order.status, tracking?.status];
    if (statuses.contains('delivered') || statuses.contains('cancelled')) return null;

    final status = order.status;
    // The delivery's estimate, or before a driver the kitchen's prep time
    // (close-out): a new prep time moves the window at the next poll.
    final eta = tracking?.arrivalEtaAt;
    final window = arrivalFor(order, eta, now: now);
    final (step, fraction) = stepFor(status, tracking?.stage);

    return LiveOrderCardContent(
      orderId: order.id,
      reference: order.reference,
      status: status,
      etaAt: eta,
      restaurantName: order.restaurant ?? tracking?.pickupRestaurant ?? tr('Your order'),
      headline: TrackingController.orderStatusLabel(order, tracking),
      sentence: ActiveOrderCard.sentence(order),
      // The city's clock, as everywhere else in the app (P10).
      etaWindow: window == null ? '' : '${_time(CityClock.wall(window.from))} – ${_time(CityClock.wall(window.to))}',
      driverName: tracking?.driverFirstName ?? '',
      vehicleModel: tracking?.driverVehicleModel ?? '',
      plate: tracking?.driverPlate ?? '',
      step: step,
      stepFraction: fraction,
      etaFrom: window?.from,
      etaTo: window?.to,
      // Only with the backend's own estimate: on time until its window has
      // passed, as the server says it.
      onTime: window == null ? null : !window.isLate,
      stage: '$status/${tracking?.stage ?? ''}',
      logoAsset: logoFor(order),
      logoUrl: order.restaurantLogoUrl,
    );
  }

  /// The arrival window: the server's own (the order's `arrival`) when it
  /// sent one, otherwise worked out from the delivery's estimate with the
  /// server's rule (OrderArrival in the API): from the five-minute mark at or
  /// before the estimate minus five minutes, for fifteen minutes; late once
  /// that has passed. None for a pickup or without an estimate.
  static ArrivalWindow? arrivalFor(CustomerOrder order, DateTime? eta, {required DateTime now}) {
    if (order.isPickup) return null;
    final given = order.arrival;
    if (given != null) {
      return given.status != null
          ? given
          : ArrivalWindow(from: given.from, to: given.to, status: now.isAfter(given.to) ? 'late' : 'on_time');
    }
    if (eta == null) return null;

    final utc = eta.toUtc();
    final start = utc.subtract(const Duration(minutes: 5));
    final from = DateTime.utc(start.year, start.month, start.day, start.hour, start.minute - start.minute % 5);
    final to = from.add(const Duration(minutes: 15));
    return ArrivalWindow(from: from, to: to, status: now.isAfter(to) ? 'late' : 'on_time');
  }

  /// The restaurant's logo bundled with the app, or null.
  static String? logoFor(CustomerOrder order) {
    final slug = order.restaurantSlug;
    if (slug == null || slug.isEmpty) return null;
    return TastyLogoAssets.logoForRestaurant(MenuBridge.localIdFor(slug));
  }

  /// Where the order is on the three-part bar: which part (0, 1, 2) and how
  /// much of it is filled. The parts are the gaps between four moments -
  /// sent, preparing, on the way, delivered. Fixed steps by stage, never a
  /// timer; the same table as the API (LiveActivities::step) and the Android
  /// widget (OrderPushReceiver.stepFor).
  static (int, double) stepFor(String status, String? stage) {
    switch (status) {
      case 'delivered':
        return (2, 1.0);
      case 'cancelled':
        return (0, 0.0);
    }

    switch (stage) {
      case 'arrived':
      case 'handover':
        return (2, 0.9);
      case 'toCustomer':
        return (2, 0.5);
      case 'pickedUp':
        return (2, 0.25);
    }

    return switch (status) {
      'scheduled' => (0, 0.1),
      'placed' => (0, 0.35),
      'accepted' => (0, 0.7),
      'preparing' => (1, 0.3),
      'ready' => (1, 0.65),
      'dispatched' => (1, 0.85),
      'picked_up' => (2, 0.25),
      _ => (0, 0.35),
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
    LiveOrderCardContent? content,
  }) async {}

  @override
  Future<void> clear() async {}
}
