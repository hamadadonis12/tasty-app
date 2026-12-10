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

/// What the card says about one order at one moment.
class LiveOrderCardContent {
  const LiveOrderCardContent({
    required this.orderId,
    required this.restaurantName,
    required this.headline,
    required this.etaWindow,
    required this.driverName,
    required this.progress,
    required this.onTime,
    required this.stage,
  });

  final String orderId;
  final String restaurantName;
  final String headline;
  final String etaWindow;
  final String driverName;
  final double progress;
  final bool? onTime;

  /// Changes when the order moves on; the card buzzes once per change.
  final String stage;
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
  LiveOrderCard({required LiveOrderSurface surface, DateTime Function()? clock})
      : _surface = surface,
        _clock = clock ?? DateTime.now;

  /// The phone's own card. Silent until main.dart hands it the real
  /// notification, so tests that touch tracking never reach the plugin.
  static final LiveOrderCard instance = LiveOrderCard(surface: _SilentSurface());

  /// Installed by main.dart: [LiveOrderNotification.instance].
  static void useSurface(LiveOrderSurface surface) => instance._surface = surface;

  LiveOrderSurface _surface;
  final DateTime Function() _clock;

  String? _shownOrderId;
  String? _shownStage;
  bool _asked = false;

  /// The order the card is showing, or null.
  String? get shownOrderId => _shownOrderId;

  /// Bring the card up to date with [order] and its [tracking].
  ///
  /// A finished order removes the card. A different order replaces it.
  Future<void> show(CustomerOrder? order, OrderTracking? tracking) async {
    if (order == null) return;

    final content = contentFor(order, tracking, now: _clock());

    if (content == null) {
      if (_shownOrderId == order.id) await clear();
      return;
    }

    // Asked once per run: the first time ever it is the order that gives the
    // prompt its context; after that the phone answers without asking.
    if (!_asked) {
      _asked = true;
      await _surface.requestPermission();
    }

    final alert = _shownOrderId != content.orderId || _shownStage != content.stage;
    _shownOrderId = content.orderId;
    _shownStage = content.stage;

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

  /// Remove the card: the order ended, or the customer signed out.
  Future<void> clear() async {
    if (_shownOrderId == null) return;
    _shownOrderId = null;
    _shownStage = null;
    await _surface.clear();
  }

  /// What the card says, or null when there is nothing left to follow.
  static LiveOrderCardContent? contentFor(CustomerOrder order, OrderTracking? tracking, {required DateTime now}) {
    final statuses = [order.status, tracking?.status];
    if (statuses.contains('delivered') || statuses.contains('cancelled')) return null;

    final status = order.status;
    final eta = tracking?.dropoffEtaAt;

    return LiveOrderCardContent(
      orderId: order.id,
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
