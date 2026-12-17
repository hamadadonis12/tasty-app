/// The backend's stable error vocabulary.
///
/// The app branches on these codes and never on the message text. Messages are
/// end-user prose: they get reworded, and they will eventually be translated,
/// and anything keyed to them breaks silently when that happens.
enum ApiErrorCode {
  unauthenticated('UNAUTHENTICATED'),
  sessionExpired('SESSION_EXPIRED'),
  accountSuspended('ACCOUNT_SUSPENDED'),
  forbidden('FORBIDDEN'),
  notFound('NOT_FOUND'),
  validationFailed('VALIDATION_FAILED'),
  idempotencyKeyReused('IDEMPOTENCY_KEY_REUSED'),

  // --- Ordering -------------------------------------------------------------
  outsideDeliveryArea('OUTSIDE_DELIVERY_AREA'),
  branchClosed('BRANCH_CLOSED'),
  itemUnavailable('ITEM_UNAVAILABLE'),
  priceChanged('PRICE_CHANGED'),
  modifierSelectionInvalid('MODIFIER_SELECTION_INVALID'),
  insufficientLoyaltyPoints('INSUFFICIENT_LOYALTY_POINTS'),
  orderAlreadyActive('ORDER_ALREADY_ACTIVE'),

  /// The locked price ran out, or was already used (audit G-119).
  quoteExpired('QUOTE_EXPIRED'),

  /// The restaurant changed a price or option after the customer was
  /// quoted (audit G-119).
  menuChanged('MENU_CHANGED'),

  /// The restaurant prices in money other than francs (tracker RM-22).
  currencyNotAccepted('CURRENCY_NOT_ACCEPTED'),

  /// The discount code was refused; the message says why (audit G-127).
  discountCodeInvalid('DISCOUNT_CODE_INVALID'),

  /// The time chosen for an order for later cannot be met (tracker G-124).
  slotUnavailable('SLOT_UNAVAILABLE'),

  /// A tip cannot be added to this order (tracker #54).
  tipNotAllowed('TIP_NOT_ALLOWED'),

  // --- Payments ---------------------------------------------------------------

  /// The chosen way to pay is not offered right now (tracker CA-14).
  paymentMethodUnavailable('PAYMENT_METHOD_UNAVAILABLE'),

  /// A payment cannot be started: nothing to pay, or the time ran out.
  paymentNotPossible('PAYMENT_NOT_POSSIBLE'),
  paymentAlreadyMade('PAYMENT_ALREADY_MADE'),

  /// The delivery is not at a point where the action makes sense - asking for
  /// a handover code before a driver has collected the order, for instance.
  invalidStageTransition('INVALID_STAGE_TRANSITION'),
  restaurantSuspended('RESTAURANT_SUSPENDED'),
  branchNotAccessible('BRANCH_NOT_ACCESSIBLE'),

  // --- Trust and safety (enterprise gaps B4) ---------------------------------

  /// A risk rule wants a code sent to the customer's own phone before this
  /// order; the retry carries the pass (CustomerServices.trust).
  stepUpRequired('STEP_UP_REQUIRED'),

  /// This phone or number is blocked; the message says to contact support.
  riskBlocked('RISK_BLOCKED'),

  // --- The wallet (docs/ops/wallet.md) ---------------------------------------

  /// The wallet, its top-ups or its transfers are switched off.
  walletUnavailable('WALLET_UNAVAILABLE'),

  /// Not enough money in the wallet.
  walletInsufficientFunds('WALLET_INSUFFICIENT_FUNDS'),

  /// Over a wallet limit; details.limit says which.
  walletLimitReached('WALLET_LIMIT_REACHED'),

  rateLimited('RATE_LIMITED'),
  providerNotConfigured('PROVIDER_NOT_CONFIGURED'),
  serverError('SERVER_ERROR'),

  /// No connection, a timeout, or a body we could not parse. Not a code the
  /// backend sends - it is what the client calls "I never got an answer".
  network('NETWORK_UNAVAILABLE'),

  /// A code this build does not know. Treated as retryable rather than fatal,
  /// so a backend that adds a code does not brick an older app.
  unknown('UNKNOWN');

  const ApiErrorCode(this.wireValue);

  final String wireValue;

  static ApiErrorCode fromWire(String? value) {
    if (value == null) return ApiErrorCode.unknown;
    for (final code in ApiErrorCode.values) {
      if (code.wireValue == value) return code;
    }
    return ApiErrorCode.unknown;
  }

  /// Whether the customer's session is over and they are a guest again.
  bool get endsSession =>
      this == ApiErrorCode.unauthenticated ||
      this == ApiErrorCode.sessionExpired ||
      this == ApiErrorCode.accountSuspended;

  /// Whether trying the same thing again could plausibly work.
  bool get isRetryable =>
      this == ApiErrorCode.network ||
      this == ApiErrorCode.serverError ||
      this == ApiErrorCode.rateLimited ||
      this == ApiErrorCode.unknown;

  /// Whether this is the backend telling the customer to look at their cart.
  ///
  /// These are not breakages. Each one means something about the order changed
  /// between building it and confirming it, and the customer has to see what
  /// before anything is charged.
  bool get needsCartReview =>
      this == ApiErrorCode.itemUnavailable ||
      this == ApiErrorCode.priceChanged ||
      this == ApiErrorCode.quoteExpired ||
      this == ApiErrorCode.menuChanged ||
      this == ApiErrorCode.modifierSelectionInvalid ||
      this == ApiErrorCode.branchClosed ||
      this == ApiErrorCode.outsideDeliveryArea ||
      // A code or points that no longer hold: the customer removes them or
      // pays the full price, having seen why (audit G-127, tracker CA-14).
      this == ApiErrorCode.discountCodeInvalid ||
      this == ApiErrorCode.insufficientLoyaltyPoints ||
      this == ApiErrorCode.slotUnavailable;
}

/// A failed call, in terms the app can act on.
class ApiFailure implements Exception {
  const ApiFailure({
    required this.code,
    required this.message,
    this.details = const {},
    this.status,
  });

  final ApiErrorCode code;

  /// The backend's end-user-safe sentence.
  ///
  /// Shown as-is. The backend already writes these for the person reading
  /// them, and re-wording them here would mean maintaining two voices for the
  /// same failure.
  final String message;

  final Map<String, dynamic> details;
  final int? status;

  /// Field-level validation messages, keyed by field name.
  Map<String, List<String>> get fieldErrors {
    final result = <String, List<String>>{};

    details.forEach((key, value) {
      if (value is List) {
        final messages = value.whereType<String>().toList();
        if (messages.isNotEmpty) result[key] = messages;
      }
    });

    return result;
  }

  String? firstErrorFor(String field) => fieldErrors[field]?.first;

  /// The first field message, whatever field it is on (audit CA-06).
  ///
  /// "Please check the highlighted fields" with nothing highlighted told the
  /// customer nothing; the real reason - number already registered, email in
  /// use, attempts left - is in one of these.
  String? get firstFieldError {
    for (final messages in fieldErrors.values) {
      if (messages.isNotEmpty) return messages.first;
    }
    return null;
  }

  /// A machine-readable hint from the backend, such as `no_account`.
  String? get hint {
    final value = details['hint'];
    return value is String ? value : null;
  }

  /// How long the server asked the app to wait, for a RATE_LIMITED refusal.
  int? get retryAfterSeconds {
    final value = details['retry_after_seconds'];
    return value is num ? value.toInt() : null;
  }

  /// The structured cart changes behind a refusal, when there are any.
  List<Map<String, dynamic>> get changes {
    final value = details['changes'];
    if (value is! List) return const [];
    return value.whereType<Map>().map((e) => e.cast<String, dynamic>()).toList();
  }

  /// The order already in flight, when the backend refused a second one.
  String? get activeOrderId => details['order_id'] as String?;

  int? get availablePoints {
    final value = details['available_points'];
    return value is int ? value : null;
  }

  @override
  String toString() => 'ApiFailure(${code.wireValue})';
}
