import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/catalogue_models.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../domain/repositories/customer_repositories.dart';
import '../../features/session/customer_session.dart';
import '../../state/cart_controller.dart';
import 'checkout_memory.dart';
import 'idempotency_key.dart';
import '../../l10n/tr.dart';
import '../../widgets/eta_window_text.dart';
import '../../services/analytics.dart';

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
  CheckoutController({required CustomerSession session, CartController? cart, CheckoutMemory? memory})
      : _session = session,
        _cart = cart ?? CartController.instance,
        _memory = memory ?? CheckoutMemory.instance {
    // A code chosen in "My codes" (plan A2) is priced with the rest.
    _discountCode = ChosenDiscountCode.code;
    // The last checkout's choices, put back as this one starts (plan C1).
    _remembered = _memory.read().then((choices) {
      if (!_leaveAtDoorTouched) _leaveAtDoor = choices.leaveAtDoor;
      _rememberedTip = choices.tipCentimes;
      notifyListeners();
      return choices;
    });
  }

  final CustomerSession _session;
  final CartController _cart;
  final CheckoutMemory _memory;

  // --- The last checkout's choices (plan C1, P1) ------------------------------

  late final Future<CheckoutChoices> _remembered;

  /// The tip given last time, offered again once the API says which tips it
  /// takes; 0 once used or when the customer chose for themselves.
  int _rememberedTip = 0;
  bool _methodTouched = false;
  bool _leaveAtDoorTouched = false;

  /// Put the last tip back when it is one of the tips offered now.
  void _offerRememberedTip(CartValidation quote) {
    final tip = _rememberedTip;
    if (tip <= 0 || _tipCentimes != 0 || isPickup) return;
    _rememberedTip = 0;
    final tips = quote.tips;
    if (tips == null || !tips.offered || !tips.presets.contains(tip)) return;
    unawaited(setTip(tip));
  }

  /// Keep what this order was placed with for next time. What does not
  /// apply to this order (no tip on a pickup, no door for cash) keeps the
  /// earlier choice.
  Future<void> _rememberChoices() async {
    final before = await _remembered;
    await _memory.write(CheckoutChoices(
      paymentMethod: _paymentMethod,
      tipCentimes: tipsOffered ? _tipCentimes : before.tipCentimes,
      leaveAtDoor: canLeaveAtDoor ? _leaveAtDoor : before.leaveAtDoor,
    ));
  }

  // --- The window for "as soon as possible" (plan F2, C2) ---------------------

  /// "20–30 min" from one estimate: the estimate less and plus 5 minutes,
  /// each to the nearest 5. Worked out by [EtaWindow], the rule the
  /// restaurant rows and the menu use, so the promise does not change from
  /// screen to screen.
  static (int, int)? etaWindow(int? minutes) {
    final b = EtaWindow.bounds(minutes);
    return b == null ? null : (b.low, b.high);
  }

  /// The window for now: delivered after the delivery estimate, ready to
  /// collect after the kitchen's time.
  (int, int)? get asapWindow => etaWindow(isPickup ? preparationMinutes : _branch?.etaMinutes);

  // --- A price that runs out (plan C3) ----------------------------------------

  Timer? _expiry;

  /// The total after a price that ran out was asked again and came back
  /// different; null when it did not move. Said above the button.
  int? get totalChangedTo => _totalChangedTo;
  int? _totalChangedTo;

  void clearTotalChanged() {
    if (_totalChangedTo == null) return;
    _totalChangedTo = null;
    notifyListeners();
  }

  /// The server holds a price until `quote_expires_at`. Just before then it
  /// is asked again, quietly, so the total on screen is always one the
  /// server will charge.
  void _watchExpiry(CartValidation quote) {
    _expiry?.cancel();
    final expires = quote.quoteExpiresAt;
    if (expires == null) return;
    // Already over by this phone's clock - a clock set wrong, or a price
    // about to go: not watched, or it would be asked again in a loop.
    // Confirm asks again anyway, as the quote is not fresh (hasFreshQuote).
    final wait = expires.difference(DateTime.now()) - const Duration(seconds: 5);
    if (wait <= Duration.zero) return;
    _expiry = Timer(wait, () async {
      if (_disposed || _order != null || _stage != CheckoutStage.ready) return;
      final shown = _quote?.payableCentimes;
      await prepare();
      final now = _quote?.payableCentimes;
      if (shown != null && now != null && now != shown) {
        _totalChangedTo = now;
        notifyListeners();
      }
    });
  }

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

  /// 'delivery', or 'pickup' when the customer collects the order at the
  /// restaurant: no driver, no delivery fee (audit G-131).
  String _fulfilment = 'delivery';

  String get fulfilment => _fulfilment;
  bool get isPickup => _fulfilment == 'pickup';

  /// Switch between delivery and collecting it, and price the cart again:
  /// the total changes (no delivery fee), so the old price no longer holds.
  Future<void> setFulfilment(String value) {
    final next = value == 'pickup' ? 'pickup' : 'delivery';
    if (next == _fulfilment) return Future.value();
    _fulfilment = next;
    _quote = null;
    _quotedAt = null;
    // The times differ (no travel for a pickup), and a pickup has no driver
    // to tip or door to leave it at.
    _slots = DeliverySlots.none;
    _scheduledFor = null;
    if (next == 'pickup') {
      _tipCentimes = 0;
      _leaveAtDoor = false;
    }
    notifyListeners();
    return prepare();
  }

  // --- Now or later (tracker G-124) -----------------------------------------

  DeliverySlots _slots = DeliverySlots.none;
  String? _scheduledFor;

  /// The times the API offers for later. None until asked, and when it
  /// offers none.
  DeliverySlots get slots => _slots;

  /// The time chosen for later, as the API sent it; null for "now".
  String? get scheduledFor => _scheduledFor;

  bool get isScheduled => _scheduledFor != null;

  /// The slot chosen, while it is still offered.
  DeliverySlot? get scheduledSlot => _scheduledFor == null ? null : _slots.byStart(_scheduledFor!);

  /// Ask the API which times this branch can take an order for later.
  Future<void> loadSlots() async {
    final branchId = _cart.branchId;
    final point = _session.deliveryPoint;
    if (branchId == null) return;

    final result = await _session.ordering.deliverySlots(
      branchId: branchId,
      fulfilment: _fulfilment,
      addressId: isPickup ? null : point?.addressId,
      lat: isPickup || point?.addressId != null ? null : point?.lat,
      lng: isPickup || point?.addressId != null ? null : point?.lng,
    );

    _slots = result.valueOrNull ?? DeliverySlots.none;

    // A time no longer offered is dropped rather than sent and refused.
    if (_scheduledFor != null && _slots.byStart(_scheduledFor!) == null) {
      _scheduledFor = null;
      notifyListeners();
      await _reprice();
      return;
    }

    notifyListeners();
  }

  /// Deliver now (null), or at one of the times from [slots]. The cart is
  /// priced again: what can be ordered depends on when the kitchen gets it.
  Future<void> scheduleFor(String? startsAt) {
    if (_stage == CheckoutStage.placing || _order != null) return Future.value();
    final next = startsAt == null || _slots.byStart(startsAt) == null ? null : startsAt;
    if (next == _scheduledFor) return Future.value();
    _scheduledFor = next;
    return _reprice();
  }

  // --- The driver's tip (tracker #54) ---------------------------------------

  int _tipCentimes = 0;

  /// The tip chosen, in centimes; 0 for none.
  int get tipCentimes => _tipCentimes;

  /// What a tip may be, as the API said with the last price.
  TipOptions? get tipOptions => _quote?.tips ?? _lastTipOptions;
  TipOptions? _lastTipOptions;

  /// Whether a tip can be chosen for this order.
  bool get tipsOffered => !isPickup && (tipOptions?.offered ?? false);

  /// Choose a tip, capped at what the API allows, and price again: the tip
  /// is part of the amount to pay.
  Future<void> setTip(int centimes) {
    if (_stage == CheckoutStage.placing || _order != null) return Future.value();
    _rememberedTip = 0;
    final max = tipOptions?.maxCentimes ?? 0;
    final next = centimes <= 0 ? 0 : (max > 0 && centimes > max ? max : centimes);
    if (next == _tipCentimes) return Future.value();
    _tipCentimes = next;
    return _reprice();
  }

  // --- Left at the door (feature #41) ---------------------------------------

  bool _leaveAtDoor = false;

  /// Asked to have the order left at the door. Only an order paid online can
  /// be: cash has to be handed over.
  bool get leaveAtDoor => _leaveAtDoor && canLeaveAtDoor;

  bool get canLeaveAtDoor => !isPickup && paysUpFront;

  void setLeaveAtDoor(bool value) {
    if (_stage == CheckoutStage.placing || _order != null) return;
    _leaveAtDoorTouched = true;
    if (value == _leaveAtDoor) return;
    _leaveAtDoor = value;
    notifyListeners();
  }

  CheckoutStage get stage => _stage;
  CartValidation? get quote => _quote;
  ApiFailure? get failure => _failure;
  CustomerOrder? get order => _order;
  ServiceableRestaurant? get branch => _branch;

  /// Where a pickup is collected (TL-050): the branch's address from its
  /// menu, or from the restaurant list.
  String? get branchAddress {
    final fromMenu = _menu?.address?.trim();
    if (fromMenu != null && fromMenu.isNotEmpty) return fromMenu;
    final fromList = _branch?.address?.trim();
    return fromList == null || fromList.isEmpty ? null : fromList;
  }

  /// How long the kitchen takes, from the branch's menu, for "ready in about".
  int? get preparationMinutes => _menu?.preparationMinutes;
  int get loyaltyPoints => _loyaltyPoints;

  List<CartChange> get changes => _quote?.changes ?? const [];

  /// Why the server will not take this cart, one sentence per problem.
  ///
  /// The server writes each `detail` in the language the request asked for
  /// (Accept-Language), so these are shown as they arrive. Empty when the
  /// server gave no reason, and the screen falls back to a generic sentence.
  List<String> get changeDetails {
    final seen = <String>{};
    return [
      for (final change in changes)
        if (change.detail.trim().isNotEmpty && seen.add(change.detail.trim()))
          change.detail.trim(),
    ];
  }

  /// The line we could not match to anything on the branch's menu.
  String? get unresolvedItem => _unresolved;

  bool get isBusy => _stage == CheckoutStage.preparing || _stage == CheckoutStage.placing;

  /// Only true once the server has said so. The app never decides this.
  bool get canPlace =>
      _stage == CheckoutStage.ready &&
      _quote?.orderable == true &&
      selectedPaymentMethod?.available == true;

  /// What the customer pays: the server's total after a valid code and
  /// points.
  int? get payableCentimes => _quote?.payableCentimes;

  /// Placed with mobile money and something to pay: the restaurant sees the
  /// order once it is paid (tracker RM-21), which OrderPayment does.
  /// Only what the wallet did not cover is paid this way (docs/ops/wallet.md).
  bool get needsPayment => _order != null && paysUpFront && _order!.leftToPay > 0;

  // --- Paying from the wallet (docs/ops/wallet.md) ---------------------------

  bool _walletOffered = false;
  int _walletBalance = 0;
  bool _useWallet = false;

  /// The wallet's state, given by the checkout screen from
  /// CustomerServices.wallet: switched on for paying, and its balance.
  void setWallet({required bool offered, required int balanceCentimes}) {
    final usable = offered && balanceCentimes > 0;
    if (usable == _walletOffered && balanceCentimes == _walletBalance) return;
    _walletOffered = usable;
    _walletBalance = balanceCentimes < 0 ? 0 : balanceCentimes;
    if (!usable) _useWallet = false;
    notifyListeners();
  }

  /// Whether the "Use wallet balance" switch is shown.
  bool get walletOffered => _walletOffered;

  int get walletBalance => _walletBalance;

  bool get useWallet => _useWallet && _walletOffered;

  void toggleWallet(bool value) {
    if (_stage == CheckoutStage.placing || _order != null || !_walletOffered) return;
    if (value == _useWallet) return;
    _useWallet = value;
    notifyListeners();
  }

  /// The part paid from the wallet: up to what there is to pay.
  int get walletCentimes {
    if (!useWallet) return 0;
    final payable = payableCentimes ?? 0;
    return payable < _walletBalance ? payable : _walletBalance;
  }

  /// What is left to pay by cash or mobile money.
  int? get leftToPayCentimes {
    final payable = payableCentimes;
    return payable == null ? null : payable - walletCentimes;
  }

  /// The wallet covers everything: no other way to pay is needed.
  bool get walletCoversAll => useWallet && (leftToPayCentimes ?? 1) <= 0;

  /// Exposed for the test that proves a retry reuses it.
  @visibleForTesting
  String? get idempotencyKey => _key;

  void useLoyaltyPoints(int points) {
    if (points == _loyaltyPoints) return;
    _loyaltyPoints = points < 0 ? 0 : points;
    notifyListeners();
  }

  // --- How the customer pays (tracker CA-14) --------------------------------

  PaymentOptions _paymentOptions = PaymentOptions.cashOnly;
  String _paymentMethod = 'cash';

  /// The ways to pay the API offers. Cash only until it has answered, and
  /// when it cannot be asked: cash always works.
  PaymentOptions get paymentOptions => _paymentOptions;

  /// cash, mpesa, orange_money or airtel_money - sent with the order.
  String get paymentMethod => _paymentMethod;

  PaymentMethodOption? get selectedPaymentMethod => _paymentOptions.byId(_paymentMethod);

  /// Paid by mobile money before the restaurant starts.
  bool get paysUpFront => selectedPaymentMethod?.prepaid == true;

  /// "Nothing is charged" is said only when the API says its payments are
  /// simulated, and only beside a way to pay that would charge. A build that
  /// takes real money never shows it.
  bool get showsSimulatedPaymentNotice => _paymentOptions.simulated && paysUpFront;

  Future<void> loadPaymentOptions() async {
    final result = await _session.ordering.paymentOptions();
    _paymentOptions = result.valueOrNull ?? PaymentOptions.cashOnly;

    // The way the customer paid last time, while it is still offered (plan
    // C1; P1: the mobile-money network they use).
    final last = (await _remembered).paymentMethod;
    if (!_methodTouched && last != null && _paymentOptions.byId(last)?.available == true) {
      _paymentMethod = last;
    } else if (_paymentOptions.byId(_paymentMethod)?.available != true) {
      final preferred = _paymentOptions.byId(_paymentOptions.defaultMethod);
      _paymentMethod = preferred?.available == true ? preferred!.id : 'cash';
    }

    notifyListeners();
  }

  void selectPaymentMethod(String id) {
    if (_stage == CheckoutStage.placing || _order != null) return;
    final option = _paymentOptions.byId(id);
    if (option == null || !option.available || id == _paymentMethod) return;
    _methodTouched = true;
    _paymentMethod = id;
    notifyListeners();
  }

  // --- Points and a discount code (tracker CA-14, audit G-127) --------------

  String? _discountCode;

  /// The code the customer entered, accepted or not. The API's answer is
  /// [discount].
  String? get discountCode => _discountCode;

  DiscountPreview? get discount => _quote?.discount;

  LoyaltyPreview? get loyalty => _quote?.loyalty;

  /// The customer's points, as the API last counted them.
  int get pointsBalance => _quote?.loyalty?.balance ?? _session.loyaltyBalance?.points ?? 0;

  bool get usesPoints => _loyaltyPoints > 0;

  /// Spend points on this order, or stop. All of them are asked for; the
  /// API uses only what the food needs, and says how many.
  Future<void> setUsePoints(bool use) {
    final next = use ? pointsBalance : 0;
    if (next == _loyaltyPoints) return Future.value();
    _loyaltyPoints = next;
    return _reprice();
  }

  /// Ask the API whether [code] takes anything off this order. Its answer,
  /// with the reason when the code is refused, is [discount].
  Future<void> applyDiscountCode(String code) {
    final next = code.trim();
    if (next.isEmpty) return removeDiscountCode();
    // Another code typed: the one chosen in "My codes" is not kept for later.
    if (ChosenDiscountCode.code != next) ChosenDiscountCode.clear();
    if (next == _discountCode && _quote?.discount != null) return Future.value();
    _discountCode = next;
    return _reprice();
  }

  Future<void> removeDiscountCode() {
    ChosenDiscountCode.clear();
    if (_discountCode == null) return Future.value();
    _discountCode = null;
    return _reprice();
  }

  /// Price again after the points or the code changed. A pricing already
  /// running was asked without the change, so it is waited for and then
  /// asked again.
  Future<void> _reprice() async {
    final running = _preparing;
    if (running != null) await running;
    _quote = null;
    _quotedAt = null;
    notifyListeners();
    await prepare();
  }

  /// Resolve the cart, then ask the server what it would cost.
  Future<void>? _preparing;
  DateTime? _quotedAt;

  /// A price from the server in the last two minutes for this same cart:
  /// Confirm uses it rather than asking again (audit CA-17). Placing the order
  /// re-prices it on the server anyway, so nothing stale can be charged.
  bool get hasFreshQuote =>
      _stage == CheckoutStage.ready &&
      _quotedAt != null &&
      _quotedFor == _basketFingerprint() &&
      DateTime.now().difference(_quotedAt!) < const Duration(minutes: 2) &&
      // Nor one the server has stopped holding (plan C3).
      (_quote?.quoteExpiresAt == null || DateTime.now().isBefore(_quote!.quoteExpiresAt!));

  String? _quotedFor;

  /// What the price was for: the basket and where it goes.
  String _basketFingerprint() {
    final point = _session.deliveryPoint;
    return [
      _cart.branchId,
      _fulfilment,
      _cart.items.length,
      _cart.subtotal.toStringAsFixed(2),
      point?.addressId,
      point?.lat,
      point?.lng,
      _loyaltyPoints,
      _discountCode,
      _scheduledFor,
      _tipCentimes,
    ].join('|');
  }

  /// Price the cart. A call while one is running waits for that one rather
  /// than starting a second (audit CA-17).
  Future<void> prepare() {
    final running = _preparing;
    if (running != null) return running;
    final tracked = _prepareOnce().whenComplete(() => _preparing = null);
    _preparing = tracked;
    return tracked;
  }

  Future<void> _prepareOnce() async {
    if (_stage == CheckoutStage.placing) return;
    _quotedAt = null;

    _stage = CheckoutStage.preparing;
    _failure = null;
    _unresolved = null;
    notifyListeners();

    final point = _session.deliveryPoint;

    if (point == null) {
      return _fail(
        ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: tr('Choose where to deliver before checking out.'),
        ),
      );
    }

    final branchId = _cart.branchId;

    if (branchId == null || _cart.items.isEmpty) {
      return _fail(
        ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: tr('Your bag is empty'),
        ),
      );
    }

    // The serviceable list is per point, so this is also the check that the
    // branch still reaches the address the customer has chosen.
    if (_session.restaurants.isEmpty) await _session.refreshDiscovery();

    // No list because the network failed is not "does not deliver here"
    // (audit CA-16): say what actually went wrong.
    final discoveryFailure = _session.discoveryFailure;
    if (_session.restaurants.isEmpty && discoveryFailure != null) {
      return _fail(discoveryFailure);
    }

    ServiceableRestaurant? branch;

    for (final candidate in _session.restaurants) {
      if (candidate.branchId == branchId) branch = candidate;
    }

    if (branch == null) {
      return _fail(
        ApiFailure(
          code: ApiErrorCode.outsideDeliveryArea,
          message: tr('{restaurant} does not deliver to {place}.', {
            'restaurant': _cart.restaurantName ?? tr('This restaurant'),
            'place': point.isSaved ? addressLabelText(point.label) : point.label,
          }),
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
          message: tr('{item} is no longer on this menu.', {'item': _unresolved ?? tr('An item')}),
        ),
      );
    }

    final result = await _session.ordering.validateCart(
      branchId: branch.branchId,
      lines: lines,
      addressId: point.addressId,
      lat: point.addressId == null ? point.lat : null,
      lng: point.addressId == null ? point.lng : null,
      fulfilment: _fulfilment,
      loyaltyPoints: _loyaltyPoints,
      discountCode: _discountCode,
      scheduledFor: _scheduledFor,
      tipCentimes: isPickup ? 0 : _tipCentimes,
    );

    result.fold(
      (quote) {
        _quote = quote;
        if (quote.tips != null) _lastTipOptions = quote.tips;
        // A time that can no longer be booked is a review: the customer
        // chooses another, or now.
        final schedule = quote.schedule;
        if (schedule != null && !schedule.bookable) {
          _quotedAt = DateTime.now();
          _quotedFor = _basketFingerprint();
          _failure = ApiFailure(
            code: ApiErrorCode.slotUnavailable,
            message: schedule.message ?? tr('That time is not available. Choose another time.'),
            details: {'reason': schedule.reason},
          );
          _stage = CheckoutStage.needsReview;
          notifyListeners();
          return;
        }
        _quotedAt = DateTime.now();
        _quotedFor = _basketFingerprint();
        _stage = quote.orderable ? CheckoutStage.ready : CheckoutStage.needsReview;
        _rekeyIfChanged(branch!.branchId, lines, point);
        if (quote.orderable) _watchExpiry(quote);
        notifyListeners();
        _offerRememberedTip(quote);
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

    // Always set by now (prepare refuses without one); this also promotes it.
    final savedAddressId = point!.addressId;

    // A pickup goes nowhere, so it needs no saved address (audit G-131).
    if (!isPickup && savedAddressId == null) {
      return _failAndReturn(
        ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: tr('Save this address to your account so the driver can find you.'),
        ),
      );
    }

    final lines = _resolveLines(_menu!);

    if (lines == null) {
      return _failAndReturn(
        ApiFailure(
          code: ApiErrorCode.itemUnavailable,
          message: tr('{item} is no longer on this menu.', {'item': _unresolved ?? tr('An item')}),
        ),
      );
    }

    _stage = CheckoutStage.placing;
    _failure = null;
    notifyListeners();

    final key = _keyFor_(branch!.branchId, lines, point);
    final quote = _quote;
    // The orders already on their way, so a lost answer is not mistaken for
    // one of them (a customer may have a few at once).
    _knownActive = {for (final o in _session.activeOrders) o.id};

    final result = await _session.ordering.placeOrder(
      branchId: branch.branchId,
      addressId: point.addressId ?? '',
      fulfilment: _fulfilment,
      // The price the customer was shown, held by the server for a few
      // minutes (audit G-119).
      quoteId: _quote?.quoteId,
      lines: lines,
      idempotencyKey: key,
      // Only what the API accepted when it priced the cart: points it
      // refused, or a code it turned down, would have the order refused.
      loyaltyPoints: quote?.loyalty?.valid == true ? _loyaltyPoints : 0,
      discountCode: quote?.discount?.valid == true ? _discountCode : null,
      paymentMethod: _paymentMethod,
      // The note the driver is actually given: the address's saved
      // instructions, or an override typed at checkout.
      deliveryInstructions: _normalisedInstructions(point),
      // What the customer was shown. The server refuses to place the order
      // at any other total and asks them to review (audit G-155).
      clientSubtotalCentimes: quote?.subtotalCentimes,
      clientTotalCentimes: quote?.totalCentimes,
      // And what they pay after the code and points (tracker RM-22), the
      // tip included (tracker #54).
      clientPayableCentimes: quote?.payableTotalCentimes,
      scheduledFor: _scheduledFor,
      tipCentimes: isPickup ? 0 : (quote?.tipCentimes ?? 0),
      leaveAtDoor: leaveAtDoor,
      // The part paid from the wallet; the server takes it with the order
      // or refuses the whole order (docs/ops/wallet.md).
      walletCentimes: walletCentimes,
    );

    return result.fold(
      (order) {
        _order = order;
        _stage = CheckoutStage.placed;
        // Kept so an unpaid mobile-money order can be swapped for another
        // way to pay without building the basket again (customer app audit
        // P0 item 5).
        _placedBasket = _cart.basketToJson();

        /*
         * Cleared once, here, and only once there is an order.
         *
         * Clearing it optimistically before the response - or again on a
         * retry - is how somebody loses a basket to a failed request.
         */
        _cart.clear();
        // The code from "My codes" was used on this order.
        ChosenDiscountCode.clear();
        // An order for later is not on its way yet (G-124): it is in the
        // history with its time, not the order being tracked.
        if (!order.isScheduled) _session.adoptPlacedOrder(order);

        // The key has done its job; the next order is a new intention.
        _key = null;
        _keyFor = null;
        _expiry?.cancel();

        // How it was paid, tipped and handed over, for next time (C1).
        unawaited(_rememberChoices());

        notifyListeners();
        Analytics.instance.track(AnalyticsEvent.placeOrder, {'order_id': order.id, 'branch_id': order.branchId, 'value': order.totalCentimes / 100, 'currency': order.currency, 'method': _paymentMethod, 'fulfilment': _fulfilment});
        return true;
      },
      (failure) {
        if (failure.code.needsCartReview) {
          _failure = failure;
          _stage = CheckoutStage.needsReview;
          notifyListeners();
          Analytics.instance.track(AnalyticsEvent.checkoutProblem, {'reason': failure.code.name});
          return false;
        }

        /*
         * A risk rule wants a code sent to the customer's phone first
         * (enterprise gaps B4). Checkout stays ready with the same key: once
         * the code is given, Confirm is tried again and carries the pass.
         */
        if (failure.code == ApiErrorCode.stepUpRequired) {
          _failure = failure;
          _stage = CheckoutStage.ready;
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
          Analytics.instance.track(AnalyticsEvent.checkoutProblem, {'reason': failure.code.name});
          return false;
        }

        return _failAndReturn(failure);
      },
    );
  }

  Map<String, dynamic>? _placedBasket;

  /// The bag an unpaid order was placed from, so it can come back if the
  /// order is cancelled to pay another way (plan P3 keeps it on the phone).
  Map<String, dynamic>? get placedBasket => _placedBasket;

  /// The orders on their way when Confirm was tapped.
  Set<String> _knownActive = const {};

  /// After an unpaid mobile-money order was cancelled: the basket comes back
  /// and checkout starts again, so the customer can pay another way (cash,
  /// another network) without rebuilding it (customer app audit P0 item 5).
  void reopenAfterCancel() {
    final basket = _placedBasket;
    if (basket != null) _cart.restoreBasket(basket);
    _placedBasket = null;
    _order = null;
    _key = null;
    _keyFor = null;
    _quote = null;
    _quotedAt = null;
    _failure = null;
    _stage = CheckoutStage.idle;
    notifyListeners();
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
    final result = await _session.ordering.activeOrders();
    CustomerOrder? order;
    // The newest order that was not already on its way before Confirm:
    // with a few orders at once, the newest one could be an older order
    // presented as the one just placed.
    for (final candidate in result.valueOrNull ?? const <CustomerOrder>[]) {
      if (!_knownActive.contains(candidate.id)) {
        order = candidate;
        break;
      }
    }

    if (order != null) {
      _order = order;
      _stage = CheckoutStage.placed;
      _placedBasket = _cart.basketToJson();
      _cart.clear();
      ChosenDiscountCode.clear();
      _session.adoptPlacedOrder(order);
      _key = null;
      _keyFor = null;
      notifyListeners();
    }

    return order;
  }

  /// Turn the cart into order lines.
  ///
  /// Reads the backend ids the cart has carried since the item was added from
  /// a backend menu. Nothing is matched by name here: a product renamed
  /// between browsing and confirming must resolve to the same product, and a
  /// renamed option must still submit the option the customer chose.
  ///
  /// @return null when a line has no backend identity, or names an id this
  /// branch's menu no longer has.
  List<CartLineRequest>? _resolveLines(BranchMenu menu) {
    final lines = <CartLineRequest>[];

    for (final line in _cart.items) {
      // A meal deal goes as one combo line at its bundle price (audit G-125),
      // if the branch still sells it; the server checks the dishes in it.
      final comboId = line.comboId;
      if (line.isCombo && comboId != null) {
        if (menu.comboById(comboId) == null) {
          _unresolved = line.name;
          return null;
        }
        lines.add(CartLineRequest.combo(comboId: comboId, quantity: line.quantity));
        continue;
      }

      final itemId = line.menuItemId;

      if (itemId == null || itemId.isEmpty) {
        // A line with no backend identity cannot be ordered. It is refused
        // rather than guessed at, because guessing means charging somebody
        // for food they did not choose.
        _unresolved = line.name;
        return null;
      }

      // Checked against the menu as it stands now: an id that has been
      // delisted since the cart was built stops the order instead of being
      // dropped out of it.
      final item = menu.itemById(itemId);

      if (item == null) {
        _unresolved = line.name;
        return null;
      }

      final available = <String>{
        for (final group in item.modifierGroups)
          for (final modifier in group.modifiers) modifier.id,
      };

      for (final chosen in line.modifierIds) {
        if (!available.contains(chosen)) {
          // The option is gone. Submitting without it would serve a different
          // dish; submitting it anyway would be refused by the backend.
          _unresolved = line.name;
          return null;
        }
      }

      lines.add(
        CartLineRequest(
          itemId: itemId,
          quantity: line.quantity,
          modifierIds: line.modifierIds,
          notes: line.noteText,
        ),
      );
    }

    return lines;
  }

  /// The key for this intention, minting one if the order has changed.
  String _keyFor_(String branchId, List<CartLineRequest> lines, DeliveryPoint point) {
    final fingerprint = _fingerprint(branchId, lines, point);

    if (_key == null || _keyFor != fingerprint) {
      _key = newIdempotencyKey();
      _keyFor = fingerprint;
    }

    return _key!;
  }

  void _rekeyIfChanged(String branchId, List<CartLineRequest> lines, DeliveryPoint point) {
    _keyFor_(branchId, lines, point);
  }

  /// Everything the order intention is made of.
  ///
  /// The branch, the address it goes to, the lines with their options, the
  /// points being spent and the instructions for the driver. A retry of the
  /// same intention keeps its key; changing any of these is a different order
  /// and gets a new one - including the address, because the same food to a
  /// different street is not the order the first key stood for.
  String _fingerprint(String branchId, List<CartLineRequest> lines, DeliveryPoint point) {
    final parts = lines
        .map((l) => '${l.identity}x${l.quantity}:${(l.modifierIds.toList()..sort()).join('+')}')
        .toList()
      ..sort();

    return [
      branchId,
      // Collecting it is a different order from having it delivered.
      _fulfilment,
      point.addressId ?? 'unsaved',
      parts.join('|'),
      _loyaltyPoints.toString(),
      _normalisedInstructions(point) ?? '',
      // Paying another way, or with another code, is another order.
      _paymentMethod,
      _discountCode ?? '',
      // So is another time, another tip or another drop-off.
      _scheduledFor ?? 'now',
      _tipCentimes.toString(),
      leaveAtDoor ? 'door' : 'hand',
      // Using the wallet, or more of it, is another order.
      walletCentimes.toString(),
    ].join('~');
  }

  /// The note the driver is given, normalised.
  ///
  /// Whitespace is collapsed so that re-typing the same sentence with a
  /// trailing space is recognised as the same intention rather than minting a
  /// new key and turning a retry into a second order.
  String? _normalisedInstructions(DeliveryPoint point) {
    final raw = _instructionsOverride ?? point.instructions;

    if (raw == null) return null;

    final collapsed = raw.trim().replaceAll(RegExp(r'\s+'), ' ');

    return collapsed.isEmpty ? null : collapsed;
  }

  /// A note typed at checkout, replacing whatever the address carries.
  String? _instructionsOverride;

  /// Override the delivery note for this order only.
  void setDeliveryInstructions(String? instructions) {
    final next = instructions?.trim().isEmpty ?? true ? null : instructions!.trim();

    if (next == _instructionsOverride) return;

    _instructionsOverride = next;
    notifyListeners();
  }

  /// What will be sent to the driver, for the checkout screen to display.
  String? get deliveryInstructions {
    final point = _session.deliveryPoint;
    return point == null ? _instructionsOverride : _normalisedInstructions(point);
  }

  /// The checkout screen asks for a price as it opens; a customer who leaves
  /// before the answer arrives must not have it land on a disposed notifier.
  bool _disposed = false;

  @override
  void notifyListeners() {
    if (!_disposed) super.notifyListeners();
  }

  @override
  void dispose() {
    _disposed = true;
    _expiry?.cancel();
    super.dispose();
  }

  void _fail(ApiFailure failure) {
    _failure = failure;
    _stage = CheckoutStage.failed;
    notifyListeners();
    Analytics.instance.track(AnalyticsEvent.checkoutProblem, {'reason': failure.code.name});
  }

  bool _failAndReturn(ApiFailure failure) {
    _fail(failure);
    return false;
  }
}
