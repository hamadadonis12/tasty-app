import 'dart:async';

import 'package:flutter/material.dart';
import 'app_state.dart';
import '../services/live_order_notification.dart';

/// 1 USD ≈ 2 700 CDF (Congolese Franc). Used for the dual-currency display
/// required by PRD FR-C-007. A real implementation would fetch this daily
/// from the backend; for the demo it stays fixed.
const double kUsdToCdf = 2700.0;

/// A single event in the customer's notifications feed — order placed,
/// preparing, picked up, arrived, marketing nudge, etc. Persisted to
/// [CartController.notifications] so the Notifications screen renders a
/// live log instead of overwriting the same row.
@immutable
class NotificationEvent {
  const NotificationEvent({
    required this.id,
    required this.title,
    required this.subtitle,
    required this.iconCodePoint,
    required this.iconFontFamily,
    required this.timestamp,
    this.isOrderEvent = false,
  });

  final String id;
  final String title;
  final String subtitle;
  /// Stored as code-point + font family so the data class stays pure-Dart.
  final int iconCodePoint;
  final String? iconFontFamily;
  final DateTime timestamp;
  /// True for in-progress order updates so the notifications screen can
  /// pin them to TODAY even before the date math runs.
  final bool isOrderEvent;
}

/// Format a USD amount as CDF, no decimals, thin-spaces between thousands.
String formatCdf(double usd) {
  final n = (usd * kUsdToCdf).round();
  final str = n.toString();
  final buf = StringBuffer();
  for (int i = 0; i < str.length; i++) {
    if (i > 0 && (str.length - i) % 3 == 0) buf.write(' ');
    buf.write(str[i]);
  }
  return '${buf.toString()} FC';
}

/// Snapshot of the cart at the moment "Confirm Order" is tapped. Used by
/// the success + tracking screens so they show the user's real order
/// instead of hard-coded mockups.
@immutable
class ActiveOrder {
  const ActiveOrder({
    required this.orderId,
    required this.restaurantName,
    required this.items,
    required this.subtotal,
    required this.deliveryFee,
    required this.serviceFee,
    required this.paymentLabel,
    required this.driverName,
    required this.driverInitials,
    required this.etaMinute,
    required this.verificationPin,
    this.discount = 0.0,
    this.tip = 0.0,
    this.contactless = false,
  });

  final String orderId;
  final String restaurantName;
  final List<CartItem> items;
  final double subtotal;
  final double deliveryFee;
  final double serviceFee;
  final String paymentLabel;
  final String driverName;
  final String driverInitials;
  /// Used to seed the live-tracking ETA ticker (`19:${etaMinute}` style).
  final int etaMinute;
  final String verificationPin;
  final double discount;
  /// Optional driver tip the customer added at checkout.
  final double tip;
  /// True when the customer chose "leave at door" contactless delivery.
  final bool contactless;

  double get total =>
      (subtotal + deliveryFee + serviceFee + tip - discount).clamp(0.0, double.infinity);
  int get itemCount => items.fold(0, (s, it) => s + it.quantity);
}

/// Snapshot of a past order for display in the order history.
@immutable
class OrderHistoryItem {
  const OrderHistoryItem({
    required this.orderId,
    required this.restaurantName,
    required this.date,
    required this.itemsDescription,
    required this.total,
    required this.image,
    required this.items,
    required this.verificationPin,
    this.driverName = '',
    this.driverInitials = '',
    this.driverVehicle = '',
    this.deliveryAddress = '',
    this.paymentLabel = 'Orange Money',
    this.deliveryFee = 0,
    this.serviceFee = 0,
  });

  final String orderId;
  final String restaurantName;
  final String date;
  final String itemsDescription;
  final double total;
  final String image;
  final List<CartItem> items;
  final String verificationPin;

  /// How it reached you — driver + delivery details shown on Order Details.
  final String driverName;
  final String driverInitials;
  final String driverVehicle;
  final String deliveryAddress;
  final String paymentLabel;
  final double deliveryFee;
  final double serviceFee;

  /// Derived so the receipt/details breakdown always reconciles to [total].
  double get subtotal =>
      (total - deliveryFee - serviceFee).clamp(0.0, double.infinity);
}


/// A rating the customer left for one order.
///
/// Demo-only: it lives in memory on this device, is never sent anywhere, and
/// "Reset demo" clears it. Tipping is deliberately absent — real money needs
/// a payment backend, and offering it here would be misleading.
@immutable
class OrderRating {
  const OrderRating({
    required this.foodStars,
    required this.driverStars,
    this.note = '',
  });

  /// 1–5.
  final int foodStars;

  /// 1–5.
  final int driverStars;

  /// Optional free-text comment.
  final String note;
}

/// A single line in the cart.
@immutable
class CartItem {
  const CartItem({
    required this.id,
    required this.name,
    required this.price,
    required this.image,
    this.modifier,
    this.quantity = 1,
    this.menuItemId,
    this.modifierIds = const <String>[],
    this.assetKey,
  });

  /// The id the UI keys this line by.
  final String id;

  /// The backend's menu-item id.
  ///
  /// What an order is actually placed against. Separate from [id] so a line
  /// added from a developer gallery - which has no backend record - is
  /// visibly unorderable rather than quietly resolved to whatever item
  /// happens to share its name.
  final String? menuItemId;

  /// The backend ids of the chosen options, in the order they were chosen.
  ///
  /// These travel with the order. [modifier] beside them is the sentence shown
  /// on the cart line and nothing more: a kitchen renaming "Extra cheese"
  /// must not change what the customer receives.
  final List<String> modifierIds;

  final String name;

  /// What the customer was shown while browsing. Never what they are charged -
  /// the server prices every line when the cart is validated.
  final double price;

  final String image;

  /// The stable handle this line's photograph was resolved by.
  final String? assetKey;

  /// The chosen options as one line of display text.
  final String? modifier;

  final int quantity;

  /// True when this line can be ordered - that is, when it came from a backend
  /// menu and carries the ids the server needs.
  bool get isOrderable => menuItemId != null && menuItemId!.isNotEmpty;

  double get lineTotal => price * quantity;

  Map<String, dynamic> toJson() => {
        'id': id,
        'menu_item_id': menuItemId,
        'modifier_ids': modifierIds,
        'name': name,
        'price': price,
        'image': image,
        'asset_key': assetKey,
        'modifier': modifier,
        'quantity': quantity,
      };

  static CartItem? fromJson(Object? json) {
    if (json is! Map) return null;
    final id = json['id'];
    final name = json['name'];
    if (id is! String || name is! String) return null;
    return CartItem(
      id: id,
      menuItemId: json['menu_item_id'] as String?,
      modifierIds: ((json['modifier_ids'] as List?) ?? const []).whereType<String>().toList(),
      name: name,
      price: (json['price'] as num?)?.toDouble() ?? 0,
      image: json['image'] as String? ?? '',
      assetKey: json['asset_key'] as String?,
      modifier: json['modifier'] as String?,
      quantity: (json['quantity'] as int?)?.clamp(1, CartController.maxQuantity) ?? 1,
    );
  }

  CartItem copyWith({int? quantity}) => CartItem(
        id: id,
        menuItemId: menuItemId,
        modifierIds: modifierIds,
        name: name,
        price: price,
        image: image,
        assetKey: assetKey,
        modifier: modifier,
        quantity: quantity ?? this.quantity,
      );
}

/// Process-wide cart state. Plain [ChangeNotifier] singleton so screens
/// can rebuild via [AnimatedBuilder] / [ListenableBuilder] without
/// dragging in a state-management dependency.
///
/// ```dart
/// CartController.instance.add(CartItem(...));
/// ListenableBuilder(
///   listenable: CartController.instance,
///   builder: (_, __) => Text('${CartController.instance.itemCount}'),
/// );
/// ```
class CartController extends ChangeNotifier {
  CartController._() {
    _initPastOrders();
    _seedNotifications();
  }
  static final CartController instance = CartController._();

  // ─── Notifications feed ─────────────────────────────────────────────
  final List<NotificationEvent> _notifications = <NotificationEvent>[];
  List<NotificationEvent> get notifications => List.unmodifiable(_notifications);

  void _seedNotifications() {
    // Nothing seeded. There is no notifications backend, and every seeded
    // item was invented: a Gold tier, a wallet top-up, a restaurant's
    // opening hours, an app update. Only events this device actually saw
    // (see [pushOrderEvent]) appear in the feed.
  }

  /// Push a live order-stage event into the notifications feed. Called by
  /// [LiveOrderTrackingScreen] on each stage transition so the customer
  /// sees a running log instead of one row that mutates.
  void pushOrderEvent({
    required String title,
    required String subtitle,
    required IconData icon,
  }) {
    _notifications.insert(0, NotificationEvent(
      id: 'order-${DateTime.now().microsecondsSinceEpoch}',
      title: title,
      subtitle: subtitle,
      iconCodePoint: icon.codePoint,
      iconFontFamily: icon.fontFamily,
      timestamp: DateTime.now(),
      isOrderEvent: true,
    ));
    notifyListeners();
  }

  final List<CartItem> _items = [];
  List<CartItem> get items => List.unmodifiable(_items);

  final List<OrderHistoryItem> _pastOrders = [];
  List<OrderHistoryItem> get pastOrders => List.unmodifiable(_pastOrders);

  /// Orders the customer or the restaurant cancelled, and orders saved but
  /// never checked out. Both back the Cancelled / Drafts tabs on the order
  /// history screen. Nothing writes to them yet — cancellation and draft
  /// carts arrive with the backend — so the tabs render their empty state.
  final List<OrderHistoryItem> _cancelledOrders = [];
  List<OrderHistoryItem> get cancelledOrders =>
      List.unmodifiable(_cancelledOrders);

  final List<OrderHistoryItem> _draftOrders = [];
  List<OrderHistoryItem> get draftOrders => List.unmodifiable(_draftOrders);

  /// Returns the whole demo to its first-run state.
  ///
  /// Backs "Reset demo" in Settings so a demonstration can be restarted
  /// cleanly: cart, active order, tracking simulation, order history,
  /// notifications, loyalty points and discounts all go back to their seeded
  /// values. Pair with [AppState.resetDemo] for preferences.
  Future<void> resetDemo() async {
    _simTimer?.cancel();
    _simTimer = null;
    _simProgress = 0.0;
    _simStage = 'placed';
    _simSpeed = 1.0;
    _simPlaying = false;

    _items.clear();
    _restaurantId = null;
    _restaurantName = null;
    _branchId = null;
    _restaurantAssetKey = null;
    _discount = 0.0;

    _activeOrder = null;
    _activeOrderHistory = null;

    _pastOrders.clear();
    _cancelledOrders.clear();
    _draftOrders.clear();
    _initPastOrders();

    _notifications.clear();
    _seedNotifications();

    // Submitted feedback must not survive a reset either.
    _ratings.clear();

    _loyaltyPoints = 12450;

    // Awaited so "Demo reset" is only reported once the lock-screen card is
    // actually gone, not merely asked to go.
    await LiveOrderNotification.instance.clear();
    notifyListeners();
  }

  void _initPastOrders() {
    _pastOrders.addAll([
      const OrderHistoryItem(
        orderId: 'TL-8941',
        restaurantName: 'Burger Lab',
        date: 'Oct 24, 2024 · 19:30',
        itemsDescription: '2× Cheese Burger EK, 1× Bone-in Wings',
        total: 34.50,
        image: 'assets/restaurants/cheese-burger-ek.jpg',
        items: [],
        verificationPin: '8427',
        driverName: 'Patrick Mbuyi',
        driverInitials: 'PM',
        driverVehicle: 'Motorbike · 9821 AB/05',
        deliveryAddress: '14 Avenue du Commerce, Gombe',
        paymentLabel: 'Orange Money',
        deliveryFee: 2.00,
        serviceFee: 1.50,
      ),
      const OrderHistoryItem(
        orderId: 'TL-5731',
        restaurantName: 'Chocolate Sarayi',
        date: 'Oct 18, 2024 · 20:15',
        itemsDescription: '1× Crêpe au chocolat, 1× Saint honoré',
        total: 22.00,
        image: 'assets/restaurants/crepe-au-chocolat.jpg',
        items: [],
        verificationPin: '5521',
        driverName: 'Christian Tshibanda',
        driverInitials: 'CT',
        driverVehicle: 'Motorbike · 4417 CD/05',
        deliveryAddress: '22 Avenue Kasa-Vubu, Kasa-Vubu',
        paymentLabel: 'Airtel Money',
        deliveryFee: 2.50,
        serviceFee: 1.00,
      ),
      const OrderHistoryItem(
        orderId: 'TL-3420',
        restaurantName: 'N’ice Cream',
        date: 'Oct 12, 2024 · 21:00',
        itemsDescription: '2× Tacos glacés, 1× Spéciale aux pistaches',
        total: 23.50,
        image: 'assets/restaurants/tacos-glaces.jpg',
        items: [],
        verificationPin: '1945',
        driverName: 'Merveille Ilunga',
        driverInitials: 'MI',
        driverVehicle: 'Motorbike · 6390 EF/05',
        deliveryAddress: '8 Boulevard du 30 Juin, Gombe',
        paymentLabel: 'Orange Money',
        deliveryFee: 3.50,
        serviceFee: 1.50,
      ),
    ]);
  }

  String _formatCurrentDate() {
    final now = DateTime.now();
    final months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    final monthStr = months[now.month - 1];
    final minuteStr = now.minute.toString().padLeft(2, '0');
    return '$monthStr ${now.day}, ${now.year} · ${now.hour}:$minuteStr';
  }


  /// The restaurant the current cart belongs to. Set on the first add and
  /// cleared on checkout / clear.
  String? _restaurantId;
  String? _restaurantName;
  String? get restaurantId => _restaurantId;
  String? get restaurantName => _restaurantName;

  /// The order that was just placed, exposed to the success and tracking
  /// screens so they can show the customer's real items + total.
  ActiveOrder? _activeOrder;
  ActiveOrder? get activeOrder => _activeOrder;

  /// History snapshot of the active order, held aside while the order is
  /// still in progress. It only gets committed to [pastOrders] once the
  /// customer confirms receipt via [markActiveOrderReceived], so an in-flight
  /// order shows as "active" — not in history — until it's actually received.
  OrderHistoryItem? _activeOrderHistory;

  double _discount = 0.0;
  double get discount => _discount;

  void applyDiscount(double amount) {
    _discount = amount;
    notifyListeners();
  }

  /// In-memory set of restaurant IDs the user has favourited this session.
  final Set<String> _favoriteRestaurantIds = <String>{};
  bool isFavorite(String restaurantId) => _favoriteRestaurantIds.contains(restaurantId);
  int get favoriteCount => _favoriteRestaurantIds.length;
  void toggleFavorite(String restaurantId) {
    final nowFavourite = _favoriteRestaurantIds.add(restaurantId);
    if (!nowFavourite) {
      _favoriteRestaurantIds.remove(restaurantId);
    }
    notifyListeners();
    onFavoriteChanged?.call(restaurantId, nowFavourite);
  }

  /// Told about each change so a signed-in customer's favourites are saved
  /// with their account (audit G-103). Set by AppState.
  void Function(String restaurantId, bool favourite)? onFavoriteChanged;

  /// The account's favourites, after signing in.
  void replaceFavorites(Iterable<String> restaurantIds) {
    _favoriteRestaurantIds
      ..clear()
      ..addAll(restaurantIds);
    notifyListeners();
  }

  // ─── Order ratings (demo-local) ──────────────────────────────────────
  /// Ratings the customer has submitted, keyed by order id.
  ///
  /// Feedback is optional and never blocks a screen: an unrated order simply
  /// offers "Rate order", and a rated one shows "Rated". Nothing leaves the
  /// device — see [OrderRating].
  final Map<String, OrderRating> _ratings = <String, OrderRating>{};

  OrderRating? ratingFor(String orderId) => _ratings[orderId];
  bool isRated(String orderId) => _ratings.containsKey(orderId);

  void submitRating({
    required String orderId,
    required int foodStars,
    required int driverStars,
    String note = '',
  }) {
    _ratings[orderId] = OrderRating(
      foodStars: foodStars,
      driverStars: driverStars,
      note: note.trim(),
    );
    notifyListeners();
  }

  /// Forget what belonged to the person who just signed out (audit CA-09):
  /// favourites, ratings and recent searches. The basket itself is kept - a
  /// guest browsing on is still the same person at the counter.
  void forgetPerson() {
    _favoriteRestaurantIds.clear();
    _ratings.clear();
    _recentSearches.clear();
    notifyListeners();
  }

  /// Recent search queries, newest-first, capped at 6.
  final List<String> _recentSearches = <String>[];
  List<String> get recentSearches => List.unmodifiable(_recentSearches);
  void pushRecentSearch(String query) {
    final q = query.trim();
    if (q.isEmpty) return;
    _recentSearches.remove(q);
    _recentSearches.insert(0, q);
    while (_recentSearches.length > 6) {
      _recentSearches.removeLast();
    }
    notifyListeners();
  }

  /// Dietary filters active in Smart Search (vegetarian, halal, etc).
  final Set<String> _dietaryFilters = <String>{};
  Set<String> get dietaryFilters => Set.unmodifiable(_dietaryFilters);
  void toggleDietary(String tag) {
    if (!_dietaryFilters.add(tag)) {
      _dietaryFilters.remove(tag);
    }
    notifyListeners();
  }

  // ─── Loyalty / Tasty Stars ────────────────────────────────────────────
  /// Current loyalty balance. Starts at 12 450 to match the demo screens.
  int _loyaltyPoints = 12450;
  int get loyaltyPoints => _loyaltyPoints;

  /// Threshold of the next tier (Platinum). Used to render the tier
  /// progress bar on the loyalty screen and the home/account widgets.
  static const int loyaltyTierTarget = 15000;
  int get pointsToNextTier => (loyaltyTierTarget - _loyaltyPoints).clamp(0, loyaltyTierTarget);

  /// IDs of rewards the user has already redeemed this session. Used to
  /// switch the per-row CTA from "Redeem" to "Redeemed".
  final Set<String> _redeemedRewardIds = <String>{};
  bool isRewardRedeemed(String id) => _redeemedRewardIds.contains(id);

  /// Spends [cost] points on a reward and adds [creditUsd] to the cart
  /// discount so the next checkout is cheaper. Returns false if the user
  /// can't afford the reward, true on success.
  bool redeemReward({
    required String id,
    required int cost,
    required double creditUsd,
  }) {
    if (_loyaltyPoints < cost || _redeemedRewardIds.contains(id)) return false;
    _loyaltyPoints -= cost;
    _redeemedRewardIds.add(id);
    _discount += creditUsd;
    notifyListeners();
    return true;
  }

  /// Awarded automatically when an order is placed: 1 point per USD spent.
  /// Called from [placeOrder] below.
  void _earnLoyaltyFromOrder(double total) {
    final earned = total.floor();
    if (earned <= 0) return;
    _loyaltyPoints += earned;
  }

  // ─── Lock-screen live order card ────────────────────────────────────
  // Mirrors the tracking simulation onto the OS notification so the customer
  // can follow the driver without unlocking the phone. Purely presentational:
  // every failure path is swallowed inside the service so a denied permission
  // can never break checkout or tracking.

  /// Wall-clock delivery window, e.g. "02:29 AM - 02:44 AM". Derived from the
  /// order's ETA and how far the simulation has already run, so the window
  /// stays honest as the delivery progresses.
  String _etaWindow(ActiveOrder order) {
    final remaining = (order.etaMinute * (1.0 - _simProgress)).round();
    final from = DateTime.now().add(Duration(minutes: remaining));
    final to = from.add(const Duration(minutes: 15));
    return '${_clock(from)} - ${_clock(to)}';
  }

  static String _clock(DateTime t) {
    final h = t.hour % 12 == 0 ? 12 : t.hour % 12;
    final m = t.minute.toString().padLeft(2, '0');
    return '${h.toString().padLeft(2, '0')}:$m ${t.hour < 12 ? 'AM' : 'PM'}';
  }

  /// Headline shown on the lock screen for each stage.
  static String _stageHeadline(String stage, String driverName) => switch (stage) {
        'preparing' => 'Your order is being prepared',
        'outForDelivery' => 'Your order is on the way',
        'arrived' => '$driverName has arrived',
        _ => 'Order confirmed',
      };

  /// Refresh the lock-screen card from the current simulation state.
  /// [alert] is true only on a stage change so progress ticks stay silent.
  void _syncLiveNotification({bool alert = false}) {
    final order = _activeOrder;
    if (order == null) return;
    LiveOrderNotification.instance.update(
      restaurantName: order.restaurantName,
      headline: _stageHeadline(_simStage, order.driverName),
      etaWindow: _etaWindow(order),
      driverName: order.driverName,
      driverVehicle: _activeOrderHistory?.driverVehicle ?? 'Motorbike',
      progress: _simProgress,
      onTime: true,
      alert: alert,
    );
  }

  // ─── Order tracking simulation ──────────────────────────────────────
  // Lives in the controller (not the screen) so the simulation continues
  // when the customer backs out of the tracking screen and resumes
  // wherever they left off.
  Timer? _simTimer;
  /// Epoch ms of the last lock-screen refresh; throttles the 100 ms sim tick.
  int _lastNotifSync = 0;
  double _simProgress = 0.0;
  String _simStage = 'placed';
  double _simSpeed = 1.0;
  bool _simPlaying = true;

  double get simProgress => _simProgress;
  String get simStage => _simStage;
  double get simSpeed => _simSpeed;
  bool get simPlaying => _simPlaying;

  /// Old API kept so the tracking screen's `updateSimulation` calls
  /// (which were previously the only writer) still compile. New code
  /// should use [startOrderSimulation] / [setSimSpeed] etc.
  void updateSimulation(double progress, String stage) {
    _simProgress = progress;
    _simStage = stage;
    notifyListeners();
  }

  void _startOrderSimulation() {
    _simTimer?.cancel();
    _simProgress = 0.0;
    _simStage = 'placed';
    _simPlaying = true;
    _lastNotifSync = 0;
    _simTimer = Timer.periodic(const Duration(milliseconds: 100), (_) {
      if (!_simPlaying) return;
      final step = 0.00167 * _simSpeed;
      _simProgress = (_simProgress + step).clamp(0.0, 1.0);
      _advanceStageIfNeeded();
      if (_simProgress >= 1.0) {
        _simPlaying = false;
        _simTimer?.cancel();
      }
      // Nudge the lock-screen progress bar at most every 5s. Stage changes
      // push their own update immediately via [_advanceStageIfNeeded].
      final now = DateTime.now().millisecondsSinceEpoch;
      if (now - _lastNotifSync > 5000) {
        _lastNotifSync = now;
        _syncLiveNotification();
      }
      notifyListeners();
    });
  }

  void _advanceStageIfNeeded() {
    final prev = _simStage;
    String next;
    if (_simProgress < 0.15) {
      next = 'placed';
    } else if (_simProgress < 0.35) {
      next = 'preparing';
    } else if (_simProgress < 0.90) {
      next = 'outForDelivery';
    } else {
      next = 'arrived';
    }
    if (next != prev) {
      _simStage = next;
      _pushStageNotification(next);
      _syncLiveNotification(alert: true);
    }
  }

  void _pushStageNotification(String stage) {
    final order = _activeOrder;
    final rName = order?.restaurantName ?? 'TastyLife';
    final dName = order?.driverName ?? 'your driver';
    switch (stage) {
      case 'preparing':
        pushOrderEvent(
          title: 'Preparing Order!',
          subtitle: 'Chef at $rName is starting on your meal.',
          icon: Icons.restaurant_menu,
        );
        break;
      case 'outForDelivery':
        pushOrderEvent(
          title: 'Rider on the Way!',
          subtitle: '$dName picked up your order.',
          icon: Icons.pedal_bike,
        );
        break;
      case 'arrived':
        pushOrderEvent(
          title: 'Driver Arrived!',
          subtitle: '$dName is outside. PIN: ${order?.verificationPin ?? "8427"}',
          icon: Icons.pin_drop,
        );
        break;
    }
  }

  void setSimSpeed(double speed) {
    _simSpeed = speed;
    _simPlaying = true;
    notifyListeners();
  }

  void toggleSimPlaying() {
    _simPlaying = !_simPlaying;
    notifyListeners();
  }

  void jumpSimToProgress(double progress) {
    _simProgress = progress.clamp(0.0, 1.0);
    _advanceStageIfNeeded();
    notifyListeners();
  }

  void resetSimulation() {
    _simTimer?.cancel();
    _simProgress = 0.0;
    _simStage = 'placed';
    _simSpeed = 1.0;
    _simPlaying = true;
    notifyListeners();
    _startOrderSimulation();
  }

  @override
  void dispose() {
    _simTimer?.cancel();
    super.dispose();
  }

  /// Attach the cart to a restaurant. If a different restaurant already
  /// owns the cart, returns false (the UI should warn before clearing).
  bool setRestaurant({
    required String id,
    required String name,
    String? branchId,
    String? assetKey,
  }) {
    if (_restaurantId != null && _restaurantId != id && _items.isNotEmpty) {
      return false;
    }

    _restaurantId = id;
    _restaurantName = name;

    /*
     * The branch is what every database-facing call names.
     *
     * A restaurant is a brand; a branch is the kitchen that will cook this and
     * the coverage that decides whether it can reach the customer at all. The
     * menu request, the cart validation and the order all carry the branch.
     */
    _branchId = branchId ?? _branchId;
    _restaurantAssetKey = assetKey ?? _restaurantAssetKey;

    return true;
  }

  String? _branchId;
  String? _restaurantAssetKey;

  /// The basket as it can be written down (audit CA-20). Prices are only
  /// what was shown; the server prices every line again at checkout.
  Map<String, dynamic> basketToJson() => {
        'restaurant_id': _restaurantId,
        'restaurant_name': _restaurantName,
        'branch_id': _branchId,
        'asset_key': _restaurantAssetKey,
        'items': _items.map((i) => i.toJson()).toList(),
      };

  /// Put back a basket saved before Android closed the app. Ignored when the
  /// customer has already started a new one.
  void restoreBasket(Map<String, dynamic> json) {
    if (_items.isNotEmpty) return;
    final items = ((json['items'] as List?) ?? const []).map(CartItem.fromJson).whereType<CartItem>().toList();
    final restaurantId = json['restaurant_id'] as String?;
    if (items.isEmpty || restaurantId == null) return;
    _restaurantId = restaurantId;
    _restaurantName = json['restaurant_name'] as String?;
    _branchId = json['branch_id'] as String?;
    _restaurantAssetKey = json['asset_key'] as String?;
    _items.addAll(items);
    notifyListeners();
  }

  /// The branch the cart's items came from, when they came from the backend.
  String? get branchId => _branchId;

  /// The stable key the storefront's bundled artwork is resolved by.
  String? get restaurantAssetKey => _restaurantAssetKey;

  /// True when every line carries the ids an order needs.
  bool get isOrderable =>
      _items.isNotEmpty && _branchId != null && _items.every((i) => i.isOrderable);

  /// Total number of units across all items (not the number of distinct lines).
  int get itemCount => _items.fold(0, (sum, it) => sum + it.quantity);

  /// Pre-fees subtotal.
  double get subtotal => _items.fold(0, (sum, it) => sum + it.lineTotal);

  /// Add an item to the cart, merging quantities if an identical line
  /// (same id + modifier) is already present.
  void add(CartItem item) {
    /*
     * Merged on what the order is made of, not on how it reads.
     *
     * Two lines are the same line when they are the same backend item with
     * the same chosen options. Comparing the display sentence instead would
     * split one line in two the moment a modifier was renamed.
     */
    final i = _items.indexWhere(
      (e) => e.menuItemId != null
          ? e.menuItemId == item.menuItemId &&
              _sameModifiers(e.modifierIds, item.modifierIds)
          : e.id == item.id && e.modifier == item.modifier,
    );
    if (i == -1) {
      _items.add(item.quantity > maxQuantity ? item.copyWith(quantity: maxQuantity) : item);
    } else {
      final total = _items[i].quantity + item.quantity;
      _items[i] = _items[i].copyWith(quantity: total > maxQuantity ? maxQuantity : total);
    }
    notifyListeners();
  }

  /// The most of one line an order may carry - the API's own limit (audit
  /// NF-094). Going past it used to end in a vague "check the highlighted
  /// fields" at Confirm.
  static const maxQuantity = 50;

  /// Whether one more of this line is allowed.
  bool canIncrease(int index) =>
      index >= 0 && index < _items.length && _items[index].quantity < maxQuantity;

  static bool _sameModifiers(List<String> a, List<String> b) {
    if (a.length != b.length) return false;

    final left = [...a]..sort();
    final right = [...b]..sort();

    for (var i = 0; i < left.length; i++) {
      if (left[i] != right[i]) return false;
    }

    return true;
  }

  void inc(int index) {
    if (!canIncrease(index)) return;
    _items[index] = _items[index].copyWith(quantity: _items[index].quantity + 1);
    notifyListeners();
  }

  void dec(int index) {
    if (index < 0 || index >= _items.length) return;
    final next = _items[index].quantity - 1;
    if (next <= 0) {
      _items.removeAt(index);
    } else {
      _items[index] = _items[index].copyWith(quantity: next);
    }
    notifyListeners();
  }

  void remove(int index) {
    if (index < 0 || index >= _items.length) return;
    _items.removeAt(index);
    notifyListeners();
  }

  void clear() {
    if (_items.isEmpty && _restaurantId == null) return;
    _items.clear();
    _restaurantId = null;
    _restaurantName = null;
    _branchId = null;
    _restaurantAssetKey = null;
    notifyListeners();
  }

  /// Drivers cycled through on placeOrder so successive demo orders don't
  /// all look like they were taken by the same person. First/last name
  /// indices rotate independently for variety.
  static const _driverFirstNames = ['Jean', 'Patrick', 'Bosco', 'Christian', 'Merveille', 'Rachel'];
  static const _driverLastNames = ['Kabila', 'Mbuyi', 'Tshibanda', 'Lumumba', 'Mukendi', 'Ilunga'];

  /// Snapshot the cart into an [ActiveOrder] and clear the cart. The
  /// active order is exposed via [activeOrder] so downstream screens (order
  /// success, live tracking) can read the real values instead of hard-coded
  /// placeholders.
  ActiveOrder placeOrder({
    required double deliveryFee,
    required double serviceFee,
    required String paymentLabel,
    double tip = 0.0,
    bool contactless = false,
  }) {
    final now = DateTime.now();
    final verificationPin = (1000 + now.millisecondsSinceEpoch % 9000).toString();
    final firstName = _driverFirstNames[now.millisecondsSinceEpoch % _driverFirstNames.length];
    final lastName = _driverLastNames[(now.millisecondsSinceEpoch ~/ 7) % _driverLastNames.length];
    final driverName = '$firstName $lastName';
    final driverInitials = '${firstName[0]}${lastName[0]}';
    final order = ActiveOrder(
      orderId: 'TL-${now.millisecondsSinceEpoch % 10000}',
      restaurantName: _restaurantName ?? 'TastyLife',
      items: List.unmodifiable(_items),
      subtotal: subtotal,
      deliveryFee: deliveryFee,
      serviceFee: serviceFee,
      paymentLabel: paymentLabel,
      driverName: driverName,
      driverInitials: driverInitials,
      etaMinute: 22 + now.second % 18,
      verificationPin: verificationPin,
      discount: _discount,
      tip: tip,
      contactless: contactless,
    );
    _activeOrder = order;
    _earnLoyaltyFromOrder(order.total);
    pushOrderEvent(
      title: 'Order Placed!',
      subtitle: '${order.restaurantName} is confirming your order.',
      icon: Icons.receipt_long,
    );
    _startOrderSimulation();

    // Ask for notification permission at the one moment it makes sense — the
    // customer just placed an order and wants to follow it. Fire-and-forget:
    // if it is denied the card simply never appears and tracking still works
    // in-app.
    LiveOrderNotification.instance.requestPermission().then((granted) {
      if (granted) _syncLiveNotification(alert: true);
    });

    // Snapshot a history record but hold it aside as *pending*. It is only
    // committed to [pastOrders] when the customer confirms receipt (see
    // [markActiveOrderReceived]) — until then the order lives in live tracking.
    _activeOrderHistory = OrderHistoryItem(
      orderId: order.orderId,
      restaurantName: order.restaurantName,
      date: _formatCurrentDate(),
      itemsDescription: _items.map((it) => '${it.quantity}× ${it.name}').join(', '),
      total: order.total,
      image: _items.isNotEmpty
          ? _items.first.image
          : 'assets/restaurants/cheese-burger-ek.jpg',
      items: List.unmodifiable(_items),
      verificationPin: verificationPin,
      driverName: order.driverName,
      driverInitials: order.driverInitials,
      driverVehicle: 'Motorbike',
      // One address source of truth — whatever the customer confirmed during
      // setup, so checkout, the receipt, the driver's drop-off and order
      // history all agree. Seeded past orders keep their own historical
      // addresses on purpose.
      deliveryAddress: AppState.instance.addressLine,
      paymentLabel: order.paymentLabel,
      deliveryFee: order.deliveryFee,
      serviceFee: order.serviceFee,
    );

    // Persist placed order to the database API service
    _items.clear();
    _discount = 0.0; // Clear dynamic discount after order success
    _restaurantId = null;
    _restaurantName = null;
    _branchId = null;
    _restaurantAssetKey = null;
    _simProgress = 0.0;
    _simStage = 'placed';
    notifyListeners();
    return order;
  }

  /// Confirm the customer has received the active order. This is the moment
  /// the order graduates from *live tracking* to *order history*: the pending
  /// history snapshot is committed to [pastOrders], the active order and its
  /// tracking simulation are cleared, so the "active order" UI (the home
  /// track-bar and the in-progress card on the orders screen) disappears and
  /// the order now appears in the past-orders list.
  ///
  /// Safe to call when there is no active order — it simply no-ops.
  void markActiveOrderReceived() {
    if (_activeOrder == null && _activeOrderHistory == null) return;
    final history = _activeOrderHistory;
    if (history != null) {
      _pastOrders.insert(0, history);
    }
    _activeOrderHistory = null;
    _activeOrder = null;
    _simTimer?.cancel();
    _simProgress = 0.0;
    _simStage = 'placed';
    _simPlaying = false;
    // Delivery is done — take the card off the lock screen.
    LiveOrderNotification.instance.clear();
    notifyListeners();
  }

  /// Seed the cart with a couple of items so the demo has something to
  /// show on first open. Only seeds if currently empty.
  void seedIfEmpty() {
    if (_items.isNotEmpty) return;
    _items.addAll(const [
      CartItem(
        id: 'poulet-mayo-wrap',
        name: 'Poulet Mayo Wrap',
        price: 8.50,
        image: 'assets/restaurants/poulet-grille-avec-des-riz.jpg',
      ),
      CartItem(
        id: 'mango-juice',
        name: 'Fresh Mango Juice',
        price: 3.00,
        image: 'assets/restaurants/tacos-glaces.jpg',
        quantity: 2,
      ),
    ]);
    notifyListeners();
  }
}
