import 'package:flutter/foundation.dart';
import '../services/analytics.dart';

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
    this.comboId,
    this.modifierIds = const <String>[],
    this.assetKey,
    this.notes,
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

  /// The backend's combo id, when this line is a meal deal (audit G-125).
  ///
  /// A combo is ordered as one line at its bundle price; the server works out
  /// the dishes in it. A line is either a dish or a combo, never both.
  final String? comboId;

  bool get isCombo => comboId != null && comboId!.isNotEmpty;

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

  /// What the customer asked the kitchen for this dish (plan O5), sent as
  /// the line's `notes`. Null when there is none.
  final String? notes;

  /// [notes] trimmed, null when empty: what makes two lines the same.
  String? get noteText {
    final t = notes?.trim() ?? '';
    return t.isEmpty ? null : t;
  }

  /// True when this line can be ordered - that is, when it came from a backend
  /// menu and carries the ids the server needs.
  bool get isOrderable => isCombo || (menuItemId != null && menuItemId!.isNotEmpty);

  double get lineTotal => price * quantity;

  Map<String, dynamic> toJson() => {
        'id': id,
        'menu_item_id': menuItemId,
        'combo_id': comboId,
        'modifier_ids': modifierIds,
        'name': name,
        'price': price,
        'image': image,
        'asset_key': assetKey,
        'modifier': modifier,
        'quantity': quantity,
        if (noteText != null) 'notes': noteText,
      };

  static CartItem? fromJson(Object? json) {
    if (json is! Map) return null;
    final id = json['id'];
    final name = json['name'];
    if (id is! String || name is! String) return null;
    return CartItem(
      id: id,
      menuItemId: json['menu_item_id'] as String?,
      comboId: json['combo_id'] as String?,
      modifierIds: ((json['modifier_ids'] as List?) ?? const []).whereType<String>().toList(),
      name: name,
      price: (json['price'] as num?)?.toDouble() ?? 0,
      image: json['image'] as String? ?? '',
      assetKey: json['asset_key'] as String?,
      modifier: json['modifier'] as String?,
      quantity: (json['quantity'] as int?)?.clamp(1, CartController.maxQuantity) ?? 1,
      notes: json['notes'] as String?,
    );
  }

  CartItem copyWith({int? quantity, double? price}) => CartItem(
        id: id,
        menuItemId: menuItemId,
        comboId: comboId,
        modifierIds: modifierIds,
        name: name,
        price: price ?? this.price,
        image: image,
        assetKey: assetKey,
        modifier: modifier,
        quantity: quantity ?? this.quantity,
        notes: notes,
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
  CartController._();
  static final CartController instance = CartController._();

  /// A bag of its own, not the app's: for working out what would go in one
  /// without touching the customer's (a reorder that may find nothing).
  CartController.detached() : this._();

  final List<CartItem> _items = [];
  List<CartItem> get items => List.unmodifiable(_items);

  /// The restaurant the current cart belongs to. Set on the first add and
  /// cleared on checkout / clear.
  String? _restaurantId;
  String? _restaurantName;
  String? get restaurantId => _restaurantId;
  String? get restaurantName => _restaurantName;

  /// The branch the bag's dishes come from, e.g. "Gombe" (staging QA P11).
  String? _branchName;
  String? get branchName => _branchName;

  /// "Burger Lab · Gombe", or null with an empty bag.
  String? get restaurantLabel {
    final name = _restaurantName;
    if (name == null) return null;
    final branch = _branchName?.trim() ?? '';
    if (branch.isEmpty || branch.toLowerCase() == name.trim().toLowerCase()) return name;
    return '$name · $branch';
  }

  /// In-memory set of restaurant IDs the user has favourited this session.
  final Set<String> _favoriteRestaurantIds = <String>{};
  bool isFavorite(String restaurantId) => _favoriteRestaurantIds.contains(restaurantId);
  int get favoriteCount => _favoriteRestaurantIds.length;

  /// The favourite restaurants' ids, for the Favourites list (TL-048).
  List<String> get favoriteIds => List.unmodifiable(_favoriteRestaurantIds);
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

  /// Forget what belonged to the person who just signed out (audit CA-09):
  /// favourites and recent searches. The basket itself is kept - a
  /// guest browsing on is still the same person at the counter.
  void forgetPerson() {
    _favoriteRestaurantIds.clear();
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

  /// Forget this phone's recent searches (TL-057).
  void clearRecentSearches() {
    if (_recentSearches.isEmpty) return;
    _recentSearches.clear();
    notifyListeners();
  }

  /// Attach the cart to a restaurant. If a different restaurant already
  /// owns the cart, returns false (the UI should warn before clearing).
  bool setRestaurant({
    required String id,
    required String name,
    String? branchId,
    String? assetKey,
    String? branchName,
  }) {
    if (_restaurantId != null && _restaurantId != id && _items.isNotEmpty) {
      return false;
    }

    _restaurantId = id;
    _restaurantName = name;
    _branchName = branchName ?? (branchId != null && branchId == _branchId ? _branchName : null);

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
        'branch_name': _branchName,
        'asset_key': _restaurantAssetKey,
        'items': _items.map((i) => i.toJson()).toList(),
        if (_changedAt != null) 'changed_at': _changedAt!.toUtc().toIso8601String(),
      };

  /// When the lines last changed (plan B4): a bag left for a day is checked
  /// again before it is trusted. Kept with the saved basket.
  DateTime? _changedAt;
  DateTime? get changedAt => _changedAt;

  /// The clock, for tests.
  @visibleForTesting
  DateTime Function() clock = DateTime.now;

  /// The lines changed: noted, then said.
  void _linesChanged() {
    _changedAt = clock();
    notifyListeners();
  }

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
    _branchName = json['branch_name'] as String?;
    _restaurantAssetKey = json['asset_key'] as String?;
    _items.addAll(items);
    // A bag put back is as old as when it was last changed, not as now.
    _changedAt = DateTime.tryParse(json['changed_at'] as String? ?? '')?.toLocal() ?? clock();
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
      (e) => item.isCombo || e.isCombo
          // The same meal deal twice is one line of two.
          ? e.comboId == item.comboId
          : e.menuItemId != null
              ? e.menuItemId == item.menuItemId &&
                  _sameModifiers(e.modifierIds, item.modifierIds) &&
                  // A note for the kitchen makes a line of its own (O5).
                  e.noteText == item.noteText
              : e.id == item.id && e.modifier == item.modifier,
    );
    if (i == -1) {
      _items.add(item.quantity > maxQuantity ? item.copyWith(quantity: maxQuantity) : item);
    } else {
      final total = _items[i].quantity + item.quantity;
      _items[i] = _items[i].copyWith(quantity: total > maxQuantity ? maxQuantity : total);
    }
    _linesChanged();
    Analytics.instance.track(AnalyticsEvent.addToBag, {'item_id': item.isCombo ? item.comboId : item.menuItemId, 'branch_id': _branchId, 'quantity': item.quantity, 'value': item.price * item.quantity});
  }

  /// Change a line already in the bag (TL-051): its options or quantity.
  /// Kept in its place; if it now matches another line, the two become one.
  void replace(CartItem old, CartItem updated) {
    final index = _items.indexOf(old);
    if (index == -1) {
      add(updated);
      return;
    }
    _items.removeAt(index);
    final same = _items.indexWhere(
      (e) =>
          !e.isCombo &&
          e.menuItemId != null &&
          e.menuItemId == updated.menuItemId &&
          _sameModifiers(e.modifierIds, updated.modifierIds) &&
          e.noteText == updated.noteText,
    );
    if (same == -1) {
      _items.insert(index, updated.quantity > maxQuantity ? updated.copyWith(quantity: maxQuantity) : updated);
    } else {
      final total = _items[same].quantity + updated.quantity;
      _items[same] = _items[same].copyWith(quantity: total > maxQuantity ? maxQuantity : total);
    }
    _linesChanged();
  }

  /// The bag as it was, to put back after Clear (TL-051).
  Map<String, dynamic> snapshot() => basketToJson();

  /// Undo a Clear: the bag comes back as it was, if nothing was added since.
  void restore(Map<String, dynamic> snapshot) => restoreBasket(snapshot);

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
    _linesChanged();
  }

  void dec(int index) {
    if (index < 0 || index >= _items.length) return;
    final next = _items[index].quantity - 1;
    if (next <= 0) {
      _items.removeAt(index);
    } else {
      _items[index] = _items[index].copyWith(quantity: next);
    }
    _linesChanged();
  }

  void remove(int index) {
    if (index < 0 || index >= _items.length) return;
    _items.removeAt(index);
    _linesChanged();
  }

  /// Put a line taken out back where it was (plan B3, "Undo"), as part of
  /// the bag it was taken from: [owner] is [snapshot] from before. Refused
  /// once the bag holds another restaurant's dishes: one order, one kitchen.
  bool putBack(CartItem line, int index, Map<String, dynamic> owner) {
    final restaurantId = owner['restaurant_id'] as String?;
    if (_items.isNotEmpty && restaurantId != _restaurantId) return false;
    if (_items.isEmpty) {
      _restaurantId = restaurantId;
      _restaurantName = owner['restaurant_name'] as String?;
      _branchId = owner['branch_id'] as String?;
      _branchName = owner['branch_name'] as String?;
      _restaurantAssetKey = owner['asset_key'] as String?;
    }
    final same = _items.indexWhere((e) => _sameLine(e, line));
    if (same == -1) {
      _items.insert(index.clamp(0, _items.length), line);
    } else {
      final total = _items[same].quantity + line.quantity;
      _items[same] = _items[same].copyWith(quantity: total > maxQuantity ? maxQuantity : total);
    }
    _linesChanged();
    return true;
  }

  /// The same dish with the same options, or the same meal deal.
  static bool _sameLine(CartItem a, CartItem b) => a.isCombo || b.isCombo
      ? a.comboId == b.comboId
      : a.menuItemId != null
          ? a.menuItemId == b.menuItemId && _sameModifiers(a.modifierIds, b.modifierIds)
          : a.id == b.id && a.modifier == b.modifier;

  /// Today's price for a line, as the server priced it when the bag was
  /// checked (plan B2). Returns the price it had, or null when no line
  /// matched or the price was already right.
  double? updatePrice({String? menuItemId, String? comboId, List<String> modifierIds = const [], required double price}) {
    for (var i = 0; i < _items.length; i++) {
      final line = _items[i];
      final match = comboId != null
          ? line.comboId == comboId
          : menuItemId != null && line.menuItemId == menuItemId && _sameModifiers(line.modifierIds, modifierIds);
      if (!match) continue;
      if ((line.price * 100).round() == (price * 100).round()) return null;
      _items[i] = line.copyWith(price: price);
      _linesChanged();
      return line.price;
    }
    return null;
  }

  bool _matches(CartItem item, String key) =>
      item.menuItemId == key || item.comboId == key || item.id == key || item.name == key;

  /// Take every line for this dish out, named by its backend id or its name
  /// as the server reported it (customer app audit P0 item 4). Returns how
  /// many lines went.
  int removeMatching(String key) {
    final before = _items.length;
    _items.removeWhere((item) => _matches(item, key));
    final removed = before - _items.length;
    if (removed > 0) _linesChanged();
    return removed;
  }

  /// Keep no more than [count] of this dish in all, as many as the
  /// restaurant has left.
  void keepAtMost(String key, int count) {
    var left = count < 0 ? 0 : count;
    final kept = <CartItem>[];
    for (final item in _items) {
      if (!_matches(item, key)) {
        kept.add(item);
        continue;
      }
      if (left <= 0) continue;
      final quantity = item.quantity <= left ? item.quantity : left;
      left -= quantity;
      kept.add(item.copyWith(quantity: quantity));
    }
    _items
      ..clear()
      ..addAll(kept);
    _linesChanged();
  }

  void clear() {
    if (_items.isEmpty && _restaurantId == null) return;
    _items.clear();
    _restaurantId = null;
    _restaurantName = null;
    _branchId = null;
    _branchName = null;
    _restaurantAssetKey = null;
    _changedAt = null;
    notifyListeners();
  }
}
