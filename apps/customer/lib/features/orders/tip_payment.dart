import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/checkout/idempotency_key.dart';
import '../../features/session/customer_session.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';

/// A tip for the driver after delivery (tracker #54).
///
/// The driver has gone, so the tip is paid by mobile money as a payment of
/// its own, within a day of delivery. All of it goes to the driver once the
/// provider confirms it. The amounts allowed are the API's ([TipOptions]).
class TipPayment extends ChangeNotifier {
  TipPayment({
    required CustomerSession session,
    required this.order,
    this.timeout = const Duration(minutes: 5),
    this.pollInterval = const Duration(seconds: 3),
  }) : _session = session;

  final CustomerSession _session;
  final CustomerOrder order;
  final Duration timeout;
  final Duration pollInterval;

  PaymentAttempt? _attempt;
  ApiFailure? _failure;
  String? _key;
  bool _paying = false;
  bool _disposed = false;

  PaymentAttempt? get attempt => _attempt;
  ApiFailure? get failure => _failure;
  bool get isPaying => _paying;
  bool get confirmed => _attempt?.succeeded == true;

  TipOptions? get options => order.tipOptions;

  /// Ask the customer's phone to pay [amountCentimes] on [method], then wait
  /// for the provider. A lost answer asked again returns the same payment.
  Future<bool> pay({required int amountCentimes, required String method, required String phone}) async {
    if (_paying || confirmed) return confirmed;

    final max = options?.maxCentimes ?? 0;
    final number = phone.trim();
    final problem = amountCentimes <= 0
        ? tr('Choose an amount.')
        : max > 0 && amountCentimes > max
            ? tr('A tip can be at most {amount}.', {'amount': formatMoney(max, options?.currency ?? order.currency)})
            : number.isEmpty
                ? tr('Enter the mobile-money number to pay from.')
                : null;

    if (problem != null) {
      _failure = ApiFailure(code: ApiErrorCode.validationFailed, message: problem);
      notifyListeners();
      return false;
    }

    _paying = true;
    _failure = null;
    notifyListeners();

    _key ??= newIdempotencyKey();
    final started = await _session.ordering.tipAfterDelivery(
      order.id,
      amountCentimes: amountCentimes,
      method: method,
      phone: number,
      idempotencyKey: _key!,
    );

    final attempt = started.valueOrNull;
    if (attempt == null) {
      final failure = started.failureOrNull!;
      if (!failure.code.isRetryable) _key = null;
      _paying = false;
      _failure = failure;
      notifyListeners();
      return false;
    }

    _attempt = attempt;
    notifyListeners();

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
    final last = _attempt;
    if (last != null && last.failed) {
      _key = null;
      _failure = ApiFailure(
        code: ApiErrorCode.paymentNotPossible,
        message: last.failureReason ?? tr('The payment did not go through. Try again.'),
      );
    } else if (last != null && !last.ended) {
      _failure = ApiFailure(
        code: ApiErrorCode.network,
        message: tr('No answer about the payment yet. Check your phone, then try again.'),
      );
    }

    notifyListeners();
    return last?.succeeded == true;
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
