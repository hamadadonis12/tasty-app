import 'package:flutter/foundation.dart';

/// One way to pay, as the API offers it at checkout (tracker CA-14).
@immutable
class PaymentMethodOption {
  const PaymentMethodOption({
    required this.id,
    required this.label,
    required this.prepaid,
    required this.available,
  });

  factory PaymentMethodOption.fromJson(Map<String, dynamic> json) =>
      PaymentMethodOption(
        id: json['id'] as String? ?? '',
        label: json['label'] as String? ?? '',
        prepaid: json['prepaid'] as bool? ?? false,
        available: json['available'] as bool? ?? false,
      );

  /// `cash`, `mpesa`, `orange_money` or `airtel_money`: what the order is
  /// placed with.
  final String id;

  /// The name in the customer's language ("Cash", "Espèces", "M-Pesa").
  final String label;

  /// Paid by mobile money before the restaurant sees the order. Cash is paid
  /// to the driver.
  final bool prepaid;

  /// Whether the API will take an order paid this way right now.
  final bool available;

  static const cash = PaymentMethodOption(
    id: 'cash',
    label: '',
    prepaid: false,
    available: true,
  );
}

/// The ways to pay at checkout, and whether payments are simulated.
@immutable
class PaymentOptions {
  const PaymentOptions({
    required this.methods,
    required this.defaultMethod,
    required this.simulated,
    this.paymentTimeoutMinutes = 15,
  });

  factory PaymentOptions.fromJson(Map<String, dynamic> json) => PaymentOptions(
    methods: ((json['methods'] as List?) ?? const [])
        .whereType<Map>()
        .map((e) => PaymentMethodOption.fromJson(e.cast<String, dynamic>()))
        .toList(growable: false),
    defaultMethod: json['default_method'] as String? ?? 'cash',
    simulated: json['simulated'] as bool? ?? false,
    paymentTimeoutMinutes: json['payment_timeout_minutes'] as int? ?? 15,
  );

  /// What checkout offers when the API could not be asked: cash, which
  /// always works, and never anything called simulated.
  static const cashOnly = PaymentOptions(
    methods: [PaymentMethodOption.cash],
    defaultMethod: 'cash',
    simulated: false,
  );

  final List<PaymentMethodOption> methods;
  final String defaultMethod;

  /// True only where the API's gateway moves no money. The "nothing is
  /// charged" notice is shown on this and on nothing else.
  final bool simulated;

  /// How long a mobile-money order waits for its payment.
  final int paymentTimeoutMinutes;

  List<PaymentMethodOption> get available =>
      methods.where((m) => m.available).toList(growable: false);

  PaymentMethodOption? byId(String id) {
    for (final method in methods) {
      if (method.id == id) return method;
    }
    return null;
  }
}

/// A mobile-money payment for an order, as the API reports it.
@immutable
class PaymentAttempt {
  const PaymentAttempt({
    required this.id,
    required this.orderId,
    required this.status,
    required this.method,
    required this.amountCentimes,
    this.payer,
    this.failureReason,
    this.simulated = false,
  });

  factory PaymentAttempt.fromJson(Map<String, dynamic> json) => PaymentAttempt(
    id: json['id'] as String? ?? '',
    orderId: json['order_id'] as String? ?? '',
    status: json['status'] as String? ?? 'pending',
    method: json['method'] as String? ?? '',
    amountCentimes: json['amount_centimes'] as int? ?? 0,
    payer: json['payer'] as String?,
    failureReason: json['failure_reason'] as String?,
    simulated: json['simulated'] as bool? ?? false,
  );

  final String id;
  final String orderId;

  /// pending, processing, succeeded, failed, cancelled or refunded.
  final String status;
  final String method;
  final int amountCentimes;

  /// The last digits of the number charged, already masked by the API.
  final String? payer;
  final String? failureReason;
  final bool simulated;

  bool get succeeded => status == 'succeeded';
  bool get ended =>
      const ['succeeded', 'failed', 'cancelled', 'refunded'].contains(status);
  bool get failed => status == 'failed' || status == 'cancelled';
}

/// What the points the customer chose take off, as the API worked it out.
@immutable
class LoyaltyPreview {
  const LoyaltyPreview({
    required this.balance,
    required this.valueCentimes,
    required this.requestedPoints,
    required this.pointsApplied,
    required this.discountCentimes,
    required this.valid,
    this.reason,
    this.message,
  });

  factory LoyaltyPreview.fromJson(Map<String, dynamic> json) => LoyaltyPreview(
    balance: json['balance'] as int? ?? 0,
    valueCentimes: json['value_centimes'] as int? ?? 0,
    requestedPoints: json['requested_points'] as int? ?? 0,
    pointsApplied: json['points_applied'] as int? ?? 0,
    discountCentimes: json['discount_centimes'] as int? ?? 0,
    valid: json['valid'] as bool? ?? false,
    reason: json['reason'] as String?,
    message: json['message'] as String?,
  );

  final int balance;
  final int valueCentimes;
  final int requestedPoints;
  final int pointsApplied;
  final int discountCentimes;
  final bool valid;

  /// sign_in_required, insufficient_points, or an API error code.
  final String? reason;

  /// Why not, in the customer's language.
  final String? message;
}

/// Whether a discount code is accepted, as the API decided (audit G-127).
@immutable
class DiscountPreview {
  const DiscountPreview({
    required this.code,
    required this.valid,
    required this.amountCentimes,
    this.reason,
    this.message,
  });

  factory DiscountPreview.fromJson(Map<String, dynamic> json) =>
      DiscountPreview(
        code: json['code'] as String? ?? '',
        valid: json['valid'] as bool? ?? false,
        amountCentimes: json['amount_minor'] as int? ?? 0,
        reason: json['reason'] as String?,
        message: json['message'] as String?,
      );

  /// The code as the API normalised it.
  final String code;
  final bool valid;
  final int amountCentimes;

  /// unknown, expired, already_used, minimum_not_met...
  final String? reason;

  /// Why not, in the customer's language.
  final String? message;
}
