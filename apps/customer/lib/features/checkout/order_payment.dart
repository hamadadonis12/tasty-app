import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/session/customer_session.dart';
import '../../l10n/tr.dart';
import 'idempotency_key.dart';

/// Paying for a mobile-money order that waits for its payment (tracker
/// RM-21).
///
/// The order exists, but the restaurant does not see it until the provider
/// confirms the payment. The customer's phone is asked to pay, the payment
/// is watched until the provider answers, and an order nobody pays for can
/// be cancelled here instead of waiting for it to expire.
class OrderPayment extends ChangeNotifier {
  OrderPayment({
    required CustomerSession session,
    required this.order,
    required this.methodLabel,
    this.simulated = false,
    this.timeout = const Duration(minutes: 15),
    this.pollInterval = const Duration(seconds: 3),
  }) : _session = session;

  final CustomerSession _session;

  /// The order waiting for its payment.
  final CustomerOrder order;

  /// The network chosen at checkout, as the API names it ("M-Pesa").
  final String methodLabel;

  /// The API said its payments are simulated: nothing is charged.
  final bool simulated;

  /// How long the order waits for its payment.
  final Duration timeout;

  /// How often a payment waiting on the customer's phone is asked about.
  final Duration pollInterval;

  PaymentAttempt? _attempt;
  ApiFailure? _failure;
  String? _key;
  bool _paying = false;
  bool _cancelled = false;
  bool _disposed = false;

  PaymentAttempt? get attempt => _attempt;

  bool get confirmed => _attempt?.succeeded == true;

  bool get cancelled => _cancelled;

  /// Still to be paid, and not cancelled.
  bool get awaiting => !confirmed && !_cancelled;

  /// A payment is being started or is waiting on the customer's phone.
  bool get isPaying => _paying;

  /// Why the last payment did not go through, in the customer's language.
  ApiFailure? get failure => _failure;

  /// Ask the customer's phone to pay, then wait for the provider's answer.
  ///
  /// The same attempt keeps its key, so a lost answer asked again returns
  /// the same payment rather than charging twice. After a payment that
  /// failed, the next attempt is a new payment with a new key.
  Future<bool> pay(String phone) async {
    if (!awaiting || _paying) return confirmed;

    final number = phone.trim();
    if (number.isEmpty) {
      _failure = ApiFailure(
        code: ApiErrorCode.validationFailed,
        message: tr('Enter the mobile-money number to pay from.'),
      );
      notifyListeners();
      return false;
    }

    _paying = true;
    _failure = null;
    notifyListeners();

    _key ??= newIdempotencyKey();
    final started = await _session.ordering.startPayment(order.id, phone: number, idempotencyKey: _key!);

    final attempt = started.valueOrNull;
    if (attempt == null) {
      final failure = started.failureOrNull!;
      // A lost answer keeps the key; anything the API refused is a new try.
      if (!failure.code.isRetryable) _key = null;
      _paying = false;
      _failure = failure;
      notifyListeners();
      return false;
    }

    _attempt = attempt;
    notifyListeners();

    return _waitForAnswer();
  }

  Future<bool> _waitForAnswer() async {
    final deadline = DateTime.now().add(timeout);

    while (!_disposed && _attempt != null && !_attempt!.ended && DateTime.now().isBefore(deadline)) {
      await Future<void>.delayed(pollInterval);
      if (_disposed) return false;

      final latest = (await _session.ordering.payment(_attempt!.id)).valueOrNull;
      if (latest != null) {
        _attempt = latest;
        notifyListeners();
      }
    }

    _paying = false;
    final attempt = _attempt;

    if (attempt != null && attempt.failed) {
      _key = null;
      _failure = ApiFailure(
        code: ApiErrorCode.paymentNotPossible,
        message: attempt.failureReason ?? tr('The payment did not go through. Try again, or cancel the order.'),
      );
    } else if (attempt != null && !attempt.ended) {
      _failure = ApiFailure(
        code: ApiErrorCode.network,
        message: tr('No answer about the payment yet. Check your phone, then try again.'),
      );
    }

    notifyListeners();
    return attempt?.succeeded == true;
  }

  /// Cancel an order that was never paid. Nothing was charged, and the API
  /// gives its points and code back.
  Future<bool> cancel() async {
    if (!awaiting || _paying) return false;

    final result = await _session.ordering.cancelOrder(order.id, idempotencyKey: newIdempotencyKey());

    return result.fold(
      (_) {
        _cancelled = true;
        unawaited(_session.refreshActiveOrder());
        notifyListeners();
        return true;
      },
      (failure) {
        _failure = failure;
        notifyListeners();
        return false;
      },
    );
  }

  @override
  void notifyListeners() {
    if (!_disposed) super.notifyListeners();
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
