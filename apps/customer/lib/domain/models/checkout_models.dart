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
    this.retryAt,
  });

  factory DiscountPreview.fromJson(Map<String, dynamic> json, {DateTime? now}) {
    final wait = (json['retry_after'] as num?)?.toInt();
    return DiscountPreview(
      code: json['code'] as String? ?? '',
      valid: json['valid'] as bool? ?? false,
      amountCentimes: json['amount_minor'] as int? ?? 0,
      reason: json['reason'] as String?,
      message: json['message'] as String?,
      retryAt: wait == null || wait <= 0 ? null : (now ?? DateTime.now()).add(Duration(seconds: wait)),
    );
  }

  /// After too many wrong codes (staging QA R7): when this account may try
  /// a code again. Null otherwise.
  final DateTime? retryAt;

  /// Too many wrong codes, and the wait is not over at [now].
  bool isWaiting([DateTime? now]) {
    final at = retryAt;
    return at != null && (now ?? DateTime.now()).isBefore(at);
  }

  /// Whole minutes left to wait, at least one while waiting.
  int minutesLeft([DateTime? now]) {
    final at = retryAt;
    if (at == null) return 0;
    final seconds = at.difference(now ?? DateTime.now()).inSeconds;
    return seconds <= 0 ? 0 : (seconds / 60).ceil();
  }

  /// The code as the API normalised it.
  final String code;
  final bool valid;
  final int amountCentimes;

  /// unknown, expired, already_used, minimum_not_met...
  final String? reason;

  /// Why not, in the customer's language.
  final String? message;
}

/// What a tip for the driver may be, in one currency (tracker #54).
///
/// The amounts come from the API: presets to tap and the most a tip can be.
/// All of a tip goes to the driver; it is never part of the order total.
@immutable
class TipOptions {
  const TipOptions({
    required this.enabled,
    required this.currency,
    required this.presets,
    required this.maxCentimes,
    this.allowed = true,
  });

  factory TipOptions.fromJson(Map<String, dynamic> json) => TipOptions(
        enabled: json['enabled'] as bool? ?? false,
        currency: json['currency'] as String? ?? 'CDF',
        presets: ((json['presets'] as List?) ?? const [])
            .whereType<int>()
            .where((p) => p > 0)
            .toList(growable: false),
        maxCentimes: json['max_centimes'] as int? ?? 0,
        allowed: json['allowed'] as bool? ?? true,
      );

  final bool enabled;
  final String currency;
  final List<int> presets;
  final int maxCentimes;

  /// False for an order with no driver to tip (a pickup).
  final bool allowed;

  /// Whether a tip can be chosen at all.
  bool get offered => enabled && allowed && maxCentimes > 0;
}

/// One time an order for later can be delivered or collected (G-124).
@immutable
class DeliverySlot {
  const DeliverySlot({required this.startsAt, required this.localTime});

  factory DeliverySlot.fromJson(Map<String, dynamic> json) => DeliverySlot(
        startsAt: json['starts_at'] as String? ?? '',
        localTime: json['local_time'] as String? ?? '',
      );

  /// The slot as the API sends it and wants it back: an ISO-8601 instant.
  final String startsAt;

  /// "18:30", on the restaurant's clock.
  final String localTime;
}

/// One day's slots, on the restaurant's calendar.
@immutable
class DeliverySlotDay {
  const DeliverySlotDay({required this.date, required this.slots});

  factory DeliverySlotDay.fromJson(Map<String, dynamic> json) => DeliverySlotDay(
        date: json['date'] as String? ?? '',
        slots: ((json['slots'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => DeliverySlot.fromJson(e.cast<String, dynamic>()))
            .where((s) => s.startsAt.isNotEmpty)
            .toList(growable: false),
      );

  /// "2026-12-03".
  final String date;
  final List<DeliverySlot> slots;
}

/// The times a branch can take an order for later (G-124), from its hours,
/// its preparation time and the travel time to the address.
@immutable
class DeliverySlots {
  const DeliverySlots({required this.enabled, required this.days, this.timezone});

  factory DeliverySlots.fromJson(Map<String, dynamic> json) => DeliverySlots(
        enabled: json['enabled'] as bool? ?? false,
        timezone: json['timezone'] as String?,
        days: ((json['days'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => DeliverySlotDay.fromJson(e.cast<String, dynamic>()))
            .where((d) => d.slots.isNotEmpty)
            .toList(growable: false),
      );

  static const none = DeliverySlots(enabled: false, days: []);

  final bool enabled;
  final List<DeliverySlotDay> days;

  /// The restaurant's clock, "Africa/Kinshasa" (QA TL-052).
  final String? timezone;

  /// "Kinshasa" when the phone keeps another clock than the restaurant, so
  /// the picker can say whose time the slots are in; null when they agree.
  String? get otherClockCity {
    for (final day in days) {
      for (final slot in day.slots) {
        final at = DateTime.tryParse(slot.startsAt)?.toLocal();
        if (at == null) continue;
        final phone = '${at.hour.toString().padLeft(2, '0')}:${at.minute.toString().padLeft(2, '0')}';
        if (phone == slot.localTime) return null;
        return (timezone ?? '').split('/').last.replaceAll('_', ' ');
      }
    }
    return null;
  }

  /// Ordering for later is offered only when there is a time to choose.
  bool get offered => enabled && days.isNotEmpty;

  /// The slot with this start, or null when it is no longer offered.
  DeliverySlot? byStart(String startsAt) {
    for (final day in days) {
      for (final slot in day.slots) {
        if (slot.startsAt == startsAt) return slot;
      }
    }
    return null;
  }
}

/// Whether the slot sent with a cart can still be booked (G-124).
@immutable
class ScheduleCheck {
  const ScheduleCheck({required this.scheduledFor, required this.bookable, this.reason, this.message});

  factory ScheduleCheck.fromJson(Map<String, dynamic> json) => ScheduleCheck(
        scheduledFor: json['scheduled_for'] as String? ?? '',
        bookable: json['bookable'] as bool? ?? false,
        reason: json['reason'] as String?,
        message: json['message'] as String?,
      );

  final String scheduledFor;
  final bool bookable;

  /// too_soon, too_far, branch_closed, not_a_slot...
  final String? reason;

  /// Why not, in the customer's language.
  final String? message;
}
