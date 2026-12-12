import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/session/customer_session.dart';
import '../../l10n/tr.dart';
import 'idempotency_key.dart';
import '../../services/analytics.dart';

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
    this.approvalWait = const Duration(minutes: 2),
  })  : _session = session,
        _openedAt = clock();

  /// The time now; a test moves it on to see what a minute of waiting
  /// looks like.
  @visibleForTesting
  static DateTime Function() clock = DateTime.now;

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

  /// How long the app waits for the customer to approve one request on their
  /// phone before it stops and offers a way out (customer app audit P0 item
  /// 5). The order itself is kept for [timeout]; this is one attempt. It
  /// used to wait the whole 15 minutes with every button disabled.
  final Duration approvalWait;

  final DateTime _openedAt;

  /// When the order stops waiting for its payment (plan P2): the API's
  /// `payment_due_at`, or [timeout] from now when it sent none.
  DateTime get payBy => order.paymentDueAt?.toLocal() ?? _openedAt.add(timeout);

  /// Seconds left to pay for the order at all; never below 0.
  int get secondsToPay {
    final left = payBy.difference(clock());
    return left.isNegative ? 0 : (left.inMilliseconds / 1000).ceil();
  }

  /// How long the phone has been asked without an answer, while it is.
  int? get secondsWaiting {
    final since = _waitingSince;
    if (since == null || !_paying) return null;
    return clock().difference(since).inSeconds;
  }

  /// After this long without an answer the customer is offered to send the
  /// request again (plan P2).
  static const offerResendAfter = Duration(seconds: 60);

  bool get offersResend => (secondsWaiting ?? 0) >= offerResendAfter.inSeconds;

  /// Stop waiting and let the wait end, so the request can be sent again.
  Future<void> stopAndWait() async {
    final done = _waitDone;
    if (!_paying || done == null) return;
    stopWaiting();
    await done.future;
  }

  DateTime? _waitingSince;
  Timer? _ticker;
  Completer<void>? _waitDone;
  bool _stopRequested = false;

  /// Seconds left to approve the request on the phone, while waiting; null
  /// when nothing is being waited for.
  int? get secondsLeft {
    final since = _waitingSince;
    if (since == null || !_paying) return null;
    final left = approvalWait - clock().difference(since);
    return left.isNegative ? 0 : (left.inMilliseconds / 1000).ceil();
  }

  /// The last wait ended with no answer from the phone, or the customer
  /// stopped it: the screen offers trying again, paying another way, or
  /// cancelling.
  bool get timedOut => _timedOut;
  bool _timedOut = false;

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
    _timedOut = false;
    _stopRequested = false;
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
      Analytics.instance.track(AnalyticsEvent.paymentFailed, {'order_id': order.id, 'method': methodLabel, 'reason': failure.code.name});
      return false;
    }

    _attempt = attempt;
    notifyListeners();

    return _waitForAnswer();
  }

  Future<bool> _waitForAnswer() async {
    final now = clock();
    final wait = approvalWait < timeout ? approvalWait : timeout;
    final deadline = now.add(wait);
    _waitingSince = now;
    _waitDone = Completer<void>();
    // A visible countdown: one tick a second while waiting.
    _ticker?.cancel();
    _ticker = Timer.periodic(const Duration(seconds: 1), (_) => notifyListeners());

    while (!_disposed &&
        !_stopRequested &&
        _attempt != null &&
        !_attempt!.ended &&
        clock().isBefore(deadline)) {
      await Future<void>.delayed(pollInterval);
      if (_disposed) {
        _ticker?.cancel();
        _waitDone?.complete();
        _waitDone = null;
        return false;
      }
      if (_stopRequested) break;

      final latest = (await _session.ordering.payment(_attempt!.id)).valueOrNull;
      if (latest != null) {
        _attempt = latest;
        notifyListeners();
      }
    }

    _ticker?.cancel();
    _ticker = null;
    _waitingSince = null;
    _paying = false;
    _waitDone?.complete();
    _waitDone = null;
    final attempt = _attempt;
    final stopped = _stopRequested;
    _stopRequested = false;

    if (attempt != null && attempt.failed) {
      _key = null;
      _failure = ApiFailure(
        code: ApiErrorCode.paymentNotPossible,
        message: attempt.failureReason ?? tr('The payment did not go through. Try again, pay another way, or cancel the order.'),
      );
    } else if (attempt != null && !attempt.ended) {
      // No answer in time, or the customer stopped waiting. The request is
      // still on the phone: the server hands back the same payment if asked
      // again, so "Check again" waits for it once more, never charges twice.
      _timedOut = true;
      _failure = ApiFailure(
        code: ApiErrorCode.network,
        message: stopped
            ? tr('You stopped waiting. If your phone still shows the request, approve it and tap Check again. Or pay another way, or cancel the order.')
            : tr('No approval from your phone yet. Approve the request on your phone and tap Check again, or pay another way, or cancel the order.'),
      );
    }

    notifyListeners();
    if (attempt != null && attempt.succeeded) Analytics.instance.track(AnalyticsEvent.paymentSuccess, {'order_id': order.id, 'method': methodLabel});
    if (attempt != null && attempt.failed) Analytics.instance.track(AnalyticsEvent.paymentFailed, {'order_id': order.id, 'method': methodLabel, 'reason': 'declined'});
    return attempt?.succeeded == true;
  }

  /// The customer stops waiting for the phone: the buttons come back. If the
  /// request is approved after all, the server still records the payment
  /// (and refunds it if the order was cancelled meanwhile).
  void stopWaiting() {
    if (!_paying || _waitingSince == null) return;
    _stopRequested = true;
    notifyListeners();
  }

  /// Cancel an order that was never paid. Nothing was charged, and the API
  /// gives its points and code back.
  Future<bool> cancel() async {
    if (!awaiting) return false;
    // Cancelling while waiting stops the wait first; the server refuses the
    // cancel if the payment went through meanwhile.
    if (_paying) {
      final done = _waitDone;
      if (done == null) return false;
      stopWaiting();
      await done.future;
      if (confirmed || _disposed) return false;
    }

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
    _ticker?.cancel();
    super.dispose();
  }
}
