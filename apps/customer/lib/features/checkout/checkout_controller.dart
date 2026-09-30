import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/catalogue_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/session/customer_session.dart';
import '../../state/cart_controller.dart';
import 'idempotency_key.dart';
import 'menu_bridge.dart';

/// Where checkout has got to.
enum CheckoutStage {
  /// Nothing asked of the server yet.
  idle,

  /// Resolving the cart against the branch menu and pricing it.
  preparing,

  /// The server has priced it and is willing to take it.
  ready,

  /// The server priced it and something changed. The customer has to look.
  needsReview,

  /// A request is in flight. No second one may start.
  placing,

  /// There is an order.
  placed,

  /// Something went wrong that is not about the cart's contents.
  failed,
}

/// Turning a cart into an order the backend accepted.
///
/// Three things live here because they belong together and nowhere else. The
/// cart's local items are resolved to the backend's menu records, so an order
/// is placed against rows the kitchen actually has. The priced quote comes
/// from the server and is displayed as-is, never recomputed locally. And the
/// idempotency key is minted once per intended order and reused for every
/// retry of it, so a lost response costs a request rather than a second
/// dinner.
class CheckoutController extends ChangeNotifier {
  CheckoutController({required CustomerSession session, CartController? cart})
      : _session = session,
        _cart = cart ?? CartController.instance;

  final CustomerSession _session;
  final CartController _cart;

  CheckoutStage _stage = CheckoutStage.idle;
  CartValidation? _quote;
  ApiFailure? _failure;
  CustomerOrder? _order;
  BranchMenu? _menu;
  ServiceableRestaurant? _branch;
  String? _unresolved;

  /// The key for the order the customer currently intends to place, and a
  /// fingerprint of what it was minted for.
  String? _key;
  String? _keyFor;

  int _loyaltyPoints = 0;

  CheckoutStage get stage => _stage;
  CartValidation? get quote => _quote;
  ApiFailure? get failure => _failure;
  CustomerOrder? get order => _order;
  ServiceableRestaurant? get branch => _branch;
  int get loyaltyPoints => _loyaltyPoints;

  List<CartChange> get changes => _quote?.changes ?? const [];

  /// The line we could not match to anything on the branch's menu.
  String? get unresolvedItem => _unresolved;

  bool get isBusy => _stage == CheckoutStage.preparing || _stage == CheckoutStage.placing;

  /// Only true once the server has said so. The app never decides this.
  bool get canPlace => _stage == CheckoutStage.ready && _quote?.orderable == true;

  /// Exposed for the test that proves a retry reuses it.
  @visibleForTesting
  String? get idempotencyKey => _key;

  void useLoyaltyPoints(int points) {
    if (points == _loyaltyPoints) return;
    _loyaltyPoints = points < 0 ? 0 : points;
    notifyListeners();
  }

  /// Resolve the cart, then ask the server what it would cost.
  Future<void> prepare() async {
    if (_stage == CheckoutStage.placing) return;

    _stage = CheckoutStage.preparing;
    _failure = null;
    _unresolved = null;
    notifyListeners();

    final point = _session.deliveryPoint;

    if (point == null) {
      return _fail(
        const ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'Choose where to deliver before checking out.',
        ),
      );
    }

    final localId = _cart.restaurantId;

    if (localId == null || _cart.items.isEmpty) {
      return _fail(
        const ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'Your cart is empty.',
        ),
      );
    }

    // The serviceable list is per point, so this is also the check that the
    // restaurant still reaches the address the customer has chosen.
    if (_session.restaurants.isEmpty) await _session.refreshDiscovery();

    final branch = MenuBridge.branchFor(localId, _session.restaurants);

    if (branch == null) {
      return _fail(
        ApiFailure(
          code: ApiErrorCode.outsideDeliveryArea,
          message: '${_cart.restaurantName ?? 'This restaurant'} does not deliver to '
              '${point.label}.',
        ),
      );
    }

    _branch = branch;

    final menu = await _session.discovery.menu(
      branchId: branch.branchId,
      lat: point.lat,
      lng: point.lng,
    );

    final loaded = menu.valueOrNull;

    if (loaded == null) return _fail(menu.failureOrNull!);

    _menu = loaded;

    final lines = _resolveLines(loaded);

    if (lines == null) {
      return _fail(
        ApiFailure(
          code: ApiErrorCode.itemUnavailable,
          message: '${_unresolved ?? 'An item'} is no longer on this menu.',
        ),
      );
    }

    final result = await _session.ordering.validateCart(
      branchId: branch.branchId,
      lines: lines,
      addressId: point.addressId,
      lat: point.addressId == null ? point.lat : null,
      lng: point.addressId == null ? point.lng : null,
    );

    result.fold(
      (quote) {
        _quote = quote;
        _stage = quote.orderable ? CheckoutStage.ready : CheckoutStage.needsReview;
        _rekeyIfChanged(branch.branchId, lines);
        notifyListeners();
      },
      (failure) {
        // A refusal that names the cart is a review, not a breakage: the
        // customer has to see what changed before anything is charged.
        if (failure.code.needsCartReview) {
          _quote = null;
          _failure = failure;
          _stage = CheckoutStage.needsReview;
          notifyListeners();
          return;
        }

        _fail(failure);
      },
    );
  }

  /// Place it.
  ///
  /// Returns true when there is an order - including when this was a retry of
  /// a request that had already succeeded without the app hearing about it.
  Future<bool> place() async {
    // The duplicate-tap guard. A second call while one is in flight is the
    // same intention, not a second order.
    if (_stage == CheckoutStage.placing) return false;
    if (_stage == CheckoutStage.placed) return true;

    final point = _session.deliveryPoint;
    final branch = _branch;
    final menu = _menu;

    if (point == null || branch == null || menu == null) {
      await prepare();
      if (_stage != CheckoutStage.ready) return false;
    }

    if (!canPlace) return false;

    if (point!.addressId == null) {
      return _failAndReturn(
        const ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'Save this address to your account so the driver can find you.',
        ),
      );
    }

    final lines = _resolveLines(_menu!);

    if (lines == null) {
      return _failAndReturn(
        ApiFailure(
          code: ApiErrorCode.itemUnavailable,
          message: '${_unresolved ?? 'An item'} is no longer on this menu.',
        ),
      );
    }

    _stage = CheckoutStage.placing;
    _failure = null;
    notifyListeners();

    final key = _keyFor_(branch!.branchId, lines);

    final result = await _session.ordering.placeOrder(
      branchId: branch.branchId,
      addressId: point.addressId!,
      lines: lines,
      idempotencyKey: key,
      loyaltyPoints: _loyaltyPoints,
      deliveryInstructions: point.line.isEmpty ? null : null,
    );

    return result.fold(
      (order) {
        _order = order;
        _stage = CheckoutStage.placed;

        /*
         * Cleared once, here, and only once there is an order.
         *
         * Clearing it optimistically before the response - or again on a
         * retry - is how somebody loses a basket to a failed request.
         */
        _cart.clear();
        _session.adoptPlacedOrder(order);

        // The key has done its job; the next order is a new intention.
        _key = null;
        _keyFor = null;

        notifyListeners();
        return true;
      },
      (failure) {
        if (failure.code.needsCartReview) {
          _failure = failure;
          _stage = CheckoutStage.needsReview;
          notifyListeners();
          return false;
        }

        /*
         * A timeout or a dropped connection leaves checkout ready, not broken.
         *
         * The server's answer never arrived, so the app does not know whether
         * the order landed - and the customer has to be able to tap Confirm
         * again. That retry carries the same key, so if the order did land
         * they are shown it rather than given a second one. Refusing the
         * retry would strand somebody whose food is already being cooked.
         */
        if (failure.code.isRetryable && _quote?.orderable == true) {
          _failure = failure;
          _stage = CheckoutStage.ready;
          notifyListeners();
          return false;
        }

        return _failAndReturn(failure);
      },
    );
  }

  /// The customer walked away from this attempt.
  ///
  /// The key goes with it: coming back later is a new intention, and reusing
  /// the old key would have the backend hand them an order they had already
  /// decided against.
  void abandon() {
    _key = null;
    _keyFor = null;
    _stage = CheckoutStage.idle;
    _quote = null;
    _failure = null;
    notifyListeners();
  }

  /// After a lost response, ask the server what actually happened.
  ///
  /// Safer than offering to submit again: if the order landed, this finds it,
  /// and the customer is shown their order rather than invited to place a
  /// second one.
  Future<CustomerOrder?> recoverAfterLostResponse() async {
    final result = await _session.ordering.activeOrder();
    final order = result.valueOrNull;

    if (order != null) {
      _order = order;
      _stage = CheckoutStage.placed;
      _cart.clear();
      _session.adoptPlacedOrder(order);
      _key = null;
      _keyFor = null;
      notifyListeners();
    }

    return order;
  }

  /// @return null when a cart line has no counterpart on this menu.
  List<CartLineRequest>? _resolveLines(BranchMenu menu) {
    final lines = <CartLineRequest>[];

    for (final line in _cart.items) {
      final item = MenuBridge.itemFor(line.name, menu);

      if (item == null) {
        _unresolved = line.name;
        return null;
      }

      final modifierIds = <String>[];

      for (final chosen in _chosenModifiers(line)) {
        final modifier = MenuBridge.modifierFor(chosen, item);
        // An option the branch no longer offers is not quietly dropped: the
        // backend would refuse the selection anyway, and silently removing it
        // means serving food the customer did not order.
        if (modifier == null) {
          _unresolved = chosen;
          return null;
        }
        modifierIds.add(modifier.id);
      }

      lines.add(
        CartLineRequest(
          itemId: item.id,
          quantity: line.quantity,
          modifierIds: modifierIds,
        ),
      );
    }

    return lines;
  }

  /// The cart stores chosen options as one display string.
  Iterable<String> _chosenModifiers(CartItem line) {
    final modifier = line.modifier;

    if (modifier == null || modifier.trim().isEmpty) return const [];

    return modifier
        .split(RegExp(r'[,·]'))
        .map((part) => part.trim())
        .where((part) => part.isNotEmpty);
  }

  /// The key for this intention, minting one if the order has changed.
  String _keyFor_(String branchId, List<CartLineRequest> lines) {
    final fingerprint = _fingerprint(branchId, lines);

    if (_key == null || _keyFor != fingerprint) {
      _key = newIdempotencyKey();
      _keyFor = fingerprint;
    }

    return _key!;
  }

  void _rekeyIfChanged(String branchId, List<CartLineRequest> lines) {
    _keyFor_(branchId, lines);
  }

  /// What the key stands for.
  ///
  /// The branch, the lines and the points being spent. A retry of the same
  /// intention keeps the key; changing the order - another item, a different
  /// quantity, more points - is a different order and gets a new one.
  String _fingerprint(String branchId, List<CartLineRequest> lines) {
    final parts = lines
        .map((l) => '${l.itemId}x${l.quantity}:${(l.modifierIds.toList()..sort()).join('+')}')
        .toList()
      ..sort();

    return '$branchId|${parts.join('|')}|$_loyaltyPoints';
  }

  void _fail(ApiFailure failure) {
    _failure = failure;
    _stage = CheckoutStage.failed;
    notifyListeners();
  }

  bool _failAndReturn(ApiFailure failure) {
    _fail(failure);
    return false;
  }
}
