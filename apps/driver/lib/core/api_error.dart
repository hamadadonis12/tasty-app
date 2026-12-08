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
  kycNotApproved('KYC_NOT_APPROVED'),
  notFound('NOT_FOUND'),
  validationFailed('VALIDATION_FAILED'),
  idempotencyKeyReused('IDEMPOTENCY_KEY_REUSED'),
  offerExpired('OFFER_EXPIRED'),
  offerTakenByAnotherDriver('OFFER_TAKEN_BY_ANOTHER_DRIVER'),
  offerNoLongerEligible('OFFER_NO_LONGER_ELIGIBLE'),
  invalidStageTransition('INVALID_STAGE_TRANSITION'),
  driverHasActiveDelivery('DRIVER_HAS_ACTIVE_DELIVERY'),
  locationStale('LOCATION_STALE'),
  handoverCodeInvalid('HANDOVER_CODE_INVALID'),
  handoverLocked('HANDOVER_LOCKED'),

  /// A photo of the hand-over is needed before it can be finished (#41).
  proofPhotoRequired('PROOF_PHOTO_REQUIRED'),
  rateLimited('RATE_LIMITED'),
  dispatchUnavailable('DISPATCH_H3_UNAVAILABLE'),
  providerNotConfigured('PROVIDER_NOT_CONFIGURED'),
  serverError('SERVER_ERROR'),

  /// No connection, a timeout, or a body we could not parse. Not a code the
  /// backend sends - it is what the client calls "I never got an answer".
  network('NETWORK_UNAVAILABLE'),

  /// The password was right and the account has two-step sign-in on (audit
  /// DA-18): a code from the authenticator app is needed. Not a code the
  /// backend sends - it answers the password with a challenge, which the
  /// repository reports this way, the challenge in `details['challenge']`.
  twoFactorRequired('TWO_FACTOR_REQUIRED'),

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

  /// Whether the driver's session is over and they must sign in again.
  bool get endsSession =>
      this == ApiErrorCode.unauthenticated ||
      this == ApiErrorCode.sessionExpired ||
      this == ApiErrorCode.accountSuspended;

  /// Whether trying the same thing again could plausibly work.
  bool get isRetryable =>
      this == ApiErrorCode.network ||
      this == ApiErrorCode.serverError ||
      this == ApiErrorCode.rateLimited ||
      this == ApiErrorCode.dispatchUnavailable ||
      this == ApiErrorCode.unknown;

  /// Whether this means the offer is gone rather than that something broke.
  bool get endsOffer =>
      this == ApiErrorCode.offerExpired ||
      this == ApiErrorCode.offerTakenByAnotherDriver ||
      this == ApiErrorCode.offerNoLongerEligible ||
      this == ApiErrorCode.notFound;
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

  /// What to do about it, when the server says - "get closer to the
  /// restaurant", "turn on your location" (audit G-150).
  String? get hint {
    final value = details['hint'];
    return value is String && value.trim().isNotEmpty ? value : null;
  }

  int? get attemptsRemaining {
    final value = details['attempts_remaining'];
    return value is int ? value : null;
  }

  /// The stages the backend would have accepted, when it refused a transition.
  List<String> get allowedStages {
    final value = details['allowed'];
    if (value is List) return value.map((e) => e.toString()).toList();
    return const [];
  }

  @override
  String toString() => 'ApiFailure(${code.wireValue})';
}
