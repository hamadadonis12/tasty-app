/// Opening an order from outside the app: a tapped push notification or the
/// lock-screen order card (RM-42).
///
/// The tap can arrive before there is anywhere to open it. When the app was
/// closed, the notification that launched it is reported while the splash is
/// still playing and the sign-in is still being restored, and a route pushed
/// then is lost. So the order is kept until Home is on screen, then opened
/// once.
class OrderLink {
  OrderLink();

  /// The app's one link. Tests make their own.
  static OrderLink instance = OrderLink();

  void Function(String? orderId)? _opener;
  bool _waiting = false;
  String? _waitingOrderId;

  /// Whether a tapped order is waiting for Home.
  bool get hasPending => _waiting;

  /// Open this order's tracker now if Home is ready, or as soon as it is.
  ///
  /// Null opens the customer's active order. Only the latest tap is kept:
  /// two notifications tapped during the splash open the second one.
  void open(String? orderId) {
    final opener = _opener;
    if (opener != null) {
      opener(orderId);
      return;
    }

    _waiting = true;
    _waitingOrderId = orderId;
  }

  /// Home is on screen and can open orders: one tapped earlier opens now.
  void attach(void Function(String? orderId) opener) {
    _opener = opener;

    if (_waiting) {
      final orderId = _waitingOrderId;
      _waiting = false;
      _waitingOrderId = null;
      opener(orderId);
    }
  }

  /// Home has gone; taps wait again.
  void detach(void Function(String? orderId) opener) {
    if (identical(_opener, opener)) _opener = null;
  }
}
