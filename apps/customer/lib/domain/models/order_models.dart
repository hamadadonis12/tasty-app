import 'package:flutter/foundation.dart';

import 'after_order_models.dart';
import 'checkout_models.dart';
import 'plus_models.dart';

/// One line the app wants priced or ordered.
///
/// Carries identifiers and quantities only. Nothing about money travels in
/// this direction: the backend prices every line from its own menu rows, and a
/// total sent from a phone is a suggestion at best.
@immutable
class CartLineRequest {
  const CartLineRequest({
    required this.itemId,
    required this.quantity,
    this.modifierIds = const [],
    this.notes,
  }) : comboId = null;

  /// A meal deal, charged at its bundle price (audit G-125).
  ///
  /// Sent as `combo_id` with no `item_id` and no options: the server's
  /// ComboPricer looks up the dishes in it and checks each one is available.
  const CartLineRequest.combo({
    required String this.comboId,
    required this.quantity,
    this.notes,
  })  : itemId = '',
        modifierIds = const [];

  /// The dish ordered. Empty for a combo line.
  final String itemId;

  /// The combo ordered, or null for a dish.
  final String? comboId;

  final int quantity;
  final List<String> modifierIds;
  final String? notes;

  bool get isCombo => comboId != null;

  /// What this line orders, telling a dish from a combo with the same id.
  String get identity => isCombo ? 'combo:$comboId' : itemId;

  Map<String, dynamic> toJson() => {
        if (isCombo) 'combo_id': comboId else 'item_id': itemId,
        'quantity': quantity,
        if (modifierIds.isNotEmpty) 'modifier_ids': modifierIds,
        if (notes != null && notes!.trim().isNotEmpty) 'notes': notes!.trim(),
      };
}

/// Something about the cart that the customer has to see before paying.
///
/// A price that moved, an item that sold out, a branch that closed, an option
/// that is no longer valid. The backend describes each one; the app renders
/// the description rather than inventing its own wording.
@immutable
class CartChange {
  const CartChange({
    required this.type,
    required this.item,
    required this.detail,
    this.itemId,
    this.group,
    this.groupId,
    this.available,
  });

  factory CartChange.fromJson(Map<String, dynamic> json) {
    return CartChange(
      type: json['type'] as String? ?? 'changed',
      item: json['item'] as String? ?? '',
      detail: json['detail'] as String? ?? '',
      itemId: json['item_id'] as String?,
      group: json['group'] as String?,
      groupId: json['group_id'] as String?,
      available: json['available'] as int?,
    );
  }

  final String type;
  final String item;
  final String detail;
  final String? itemId;
  final String? group;
  final String? groupId;
  final int? available;

  bool get isModifierProblem => type.startsWith('modifier_');
}

/// The backend's answer to "what would this cart cost right now".
///
/// Advisory, and the backend says so in its own response. Everything here is
/// checked again inside the transaction that writes the order, so nothing the
/// app does with this can change what a customer is charged.
@immutable
class CartValidation {
  const CartValidation({
    required this.branchId,
    required this.lines,
    required this.subtotalCentimes,
    required this.deliveryFeeCentimes,
    required this.totalCentimes,
    required this.changes,
    required this.orderable,
    required this.deliveryFeeBasis,
    this.smallOrderFeeCentimes = 0,
    this.busyFeeCentimes = 0,
    this.taxCentimes = 0,
    this.taxLabel,
    this.taxInclusive = false,
    this.quoteId,
    this.quoteExpiresAt,
    this.fulfilment = 'delivery',
    this.discount,
    this.loyalty,
    this.payableTotalCentimes,
    this.tipCentimes = 0,
    this.tips,
    this.schedule,
    this.plus,
    this.rewardVoucherCentimes = 0,
  });

  factory CartValidation.fromJson(Map<String, dynamic> json) {
    final tax = json['tax'] is Map ? (json['tax'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final quote = json['quote'] is Map ? (json['quote'] as Map).cast<String, dynamic>() : const <String, dynamic>{};

    return CartValidation(
      // A discount code and points, as the API priced them (tracker CA-14,
      // audit G-127), and what is left to pay after them.
      discount: json['discount'] is Map
          ? DiscountPreview.fromJson((json['discount'] as Map).cast<String, dynamic>())
          : null,
      loyalty: json['loyalty'] is Map
          ? LoyaltyPreview.fromJson((json['loyalty'] as Map).cast<String, dynamic>())
          : null,
      payableTotalCentimes: json['payable_total_centimes'] as int?,
      // TastyLife Plus free delivery, or what it would save, and a
      // free-delivery voucher bought with points (TastyLife Plus package).
      plus: PlusCheckout.fromJson(json['plus']),
      rewardVoucherCentimes: ((json['reward_voucher'] as Map?)?['amount_centimes'] as num?)?.toInt() ?? 0,
      // The driver's tip, in the amount to pay, and the choices offered
      // (tracker #54).
      tipCentimes: json['tip_centimes'] as int? ?? 0,
      tips: json['tips'] is Map ? TipOptions.fromJson((json['tips'] as Map).cast<String, dynamic>()) : null,
      // Whether the time chosen for later can still be booked (G-124).
      schedule: json['schedule'] is Map
          ? ScheduleCheck.fromJson((json['schedule'] as Map).cast<String, dynamic>())
          : null,
      // Fees and tax from the rules administrators set (audit G-115).
      smallOrderFeeCentimes: json['small_order_fee_centimes'] as int? ?? 0,
      // The busy-time delivery fee (tracker G-124); 0 outside busy times.
      busyFeeCentimes: json['busy_fee_centimes'] as int? ?? 0,
      taxCentimes: tax['tax_centimes'] as int? ?? 0,
      taxLabel: tax['label'] as String?,
      taxInclusive: tax['inclusive'] as bool? ?? false,
      // The price, held for a few minutes under this id (audit G-119).
      quoteId: quote['id'] as String?,
      quoteExpiresAt: DateTime.tryParse(quote['expires_at'] as String? ?? ''),
      fulfilment: json['fulfilment'] as String? ?? 'delivery',
      branchId: json['branch_id'] as String? ?? '',
      lines: ((json['lines'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => PricedLine.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      subtotalCentimes: json['subtotal_centimes'] as int? ?? 0,
      deliveryFeeCentimes: json['delivery_fee_centimes'] as int? ?? 0,
      totalCentimes: json['total_centimes'] as int? ?? 0,
      deliveryFeeBasis: json['delivery_fee_basis'] as String? ?? '',
      changes: ((json['changes'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => CartChange.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      orderable: json['orderable'] as bool? ?? false,
    );
  }

  final String branchId;
  final List<PricedLine> lines;
  final int subtotalCentimes;
  final int deliveryFeeCentimes;
  final int totalCentimes;
  final String deliveryFeeBasis;
  final List<CartChange> changes;
  final bool orderable;

  /// A fee for a small order, when the zone's rule sets one.
  final int smallOrderFeeCentimes;

  /// Extra on the delivery fee at busy times (tracker G-124). Already in
  /// [totalCentimes]; shown as its own line so the customer sees it.
  final int busyFeeCentimes;

  /// VAT: added to the total, or already in the prices when [taxInclusive].
  final int taxCentimes;
  final String? taxLabel;
  final bool taxInclusive;

  /// The locked price: placing the order with this id before
  /// [quoteExpiresAt] charges exactly these amounts.
  final String? quoteId;
  final DateTime? quoteExpiresAt;

  /// 'delivery', or 'pickup' when the customer collects it (audit G-131).
  final String fulfilment;

  /// The discount code sent with this cart, accepted or with the reason it
  /// was not. Null when no code was sent.
  final DiscountPreview? discount;

  /// The customer's points and what the chosen ones take off. Null for a
  /// guest who asked for none.
  final LoyaltyPreview? loyalty;

  /// What the customer pays after a valid code and points, and with the
  /// tip. Sent back when the order is placed; the server refuses any other
  /// amount.
  final int? payableTotalCentimes;

  /// The tip for the driver included in [payableTotalCentimes] (#54).
  final int tipCentimes;

  /// What a tip may be for this cart; null from an API without tips.
  final TipOptions? tips;

  /// The answer about the time chosen for later, or null for "now".
  final ScheduleCheck? schedule;

  /// TastyLife Plus at this checkout; null from an API without Plus.
  final PlusCheckout? plus;

  /// What a free-delivery voucher bought with points takes off; in
  /// [payableTotalCentimes].
  final int rewardVoucherCentimes;

  /// The part of the total TastyLife Plus free delivery takes off.
  int get plusSavingCentimes => plus?.applied == true ? plus!.savingCentimes : 0;

  /// The amount to pay: [payableTotalCentimes], or the total from an API
  /// that does not send it.
  int get payableCentimes => payableTotalCentimes ?? totalCentimes;

  /// The part of the total a valid code takes off.
  int get codeDiscountCentimes => discount?.valid == true ? discount!.amountCentimes : 0;

  /// The part of the total the points take off.
  int get pointsDiscountCentimes => loyalty?.valid == true ? loyalty!.discountCentimes : 0;

  bool get isPickup => fulfilment == 'pickup';

  /// True when the fee came from the H3 ring placeholder rather than a real
  /// routing provider, so the UI can say so instead of implying a fare.
  bool get deliveryFeeIsPlaceholder => deliveryFeeBasis.contains('placeholder');
}

@immutable
class PricedLine {
  const PricedLine({
    required this.itemId,
    required this.name,
    required this.quantity,
    required this.unitPriceCentimes,
    required this.lineTotalCentimes,
    required this.modifiers,
    this.notes,
  });

  factory PricedLine.fromJson(Map<String, dynamic> json) {
    return PricedLine(
      itemId: json['item_id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      quantity: json['quantity'] as int? ?? 0,
      unitPriceCentimes: json['unit_price_centimes'] as int? ?? 0,
      lineTotalCentimes: json['line_total_centimes'] as int? ?? 0,
      notes: json['notes'] as String?,
      modifiers: ((json['modifiers'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => PricedModifier.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String itemId;
  final String name;
  final int quantity;
  final int unitPriceCentimes;
  final int lineTotalCentimes;
  final String? notes;
  final List<PricedModifier> modifiers;
}

@immutable
class PricedModifier {
  const PricedModifier({required this.name, required this.priceDeltaCentimes, this.id});

  factory PricedModifier.fromJson(Map<String, dynamic> json) => PricedModifier(
        id: json['id'] as String?,
        name: json['name'] as String? ?? '',
        priceDeltaCentimes: json['price_delta_centimes'] as int? ?? 0,
      );

  final String? id;
  final String name;
  final int priceDeltaCentimes;
}

/// An order the backend has accepted, as the customer's receipt.
@immutable
class CustomerOrder {
  const CustomerOrder({
    required this.id,
    required this.reference,
    required this.status,
    required this.isActive,
    required this.totalCentimes,
    required this.itemCount,
    this.restaurant,
    this.branch,
    this.branchId,
    this.firstItem,
    this.placedAt,
    this.deliveredAt,
    this.items = const [],
    this.totals,
    this.address,
    this.cancellationReason,
    this.fulfilment = 'delivery',
    this.adjustments = const [],
    this.refunds = const [],
    this.deliveryFailureMessage,
    this.scheduledFor,
    this.scheduledLocalDate,
    this.scheduledLocalTime,
    this.scheduledTimezone,
    this.isScheduled = false,
    this.canCancel,
    this.tipCentimes = 0,
    this.amountDueCentimes,
    this.walletPaidCentimes = 0,
    this.leftToPayCentimes,
    this.tipCanAddUntil,
    this.tipOptions,
    this.leaveAtDoor = false,
    this.proofPhotoUrl,
    this.leftAtDoor = false,
    this.currency = 'CDF',
    this.alsoActive = const [],
    this.awaitingPayment = false,
    this.paymentMethod,
    this.paymentDueAt,
    this.paidAt,
    this.cancellationCode,
    this.arrival,
    this.restaurantSlug,
    this.statusHistory = const [],
    this.cancelledAt,
    this.lateCancel,
    this.callsAllowedUntil,
    this.restaurantLogoUrl,
    this.restaurantCoverUrl,
    this.onTime,
  });

  factory CustomerOrder.fromJson(Map<String, dynamic> json) {
    final failure = json['delivery_failure'] is Map
        ? (json['delivery_failure'] as Map).cast<String, dynamic>()
        : null;
    final tip = json['tip'] is Map ? (json['tip'] as Map).cast<String, dynamic>() : null;
    final local = json['scheduled_local'] is Map ? (json['scheduled_local'] as Map).cast<String, dynamic>() : null;
    final proof = json['proof_of_delivery'] is Map
        ? (json['proof_of_delivery'] as Map).cast<String, dynamic>()
        : null;

    return CustomerOrder(
      // When it should arrive, as the server worked it out from the
      // delivery's estimate (HungerStation pass); null when there is none.
      arrival: json['arrival'] is Map
          ? ArrivalWindow.fromJson((json['arrival'] as Map).cast<String, dynamic>())
          : null,
      restaurantSlug: json['restaurant_slug'] as String?,
      // Each step and when it happened, for the timeline (plan T2). Empty
      // from an API that does not send it: the steps then show no times.
      statusHistory: ((json['status_history'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => OrderStatusChange.fromJson(e.cast<String, dynamic>()))
          .whereType<OrderStatusChange>()
          .toList(growable: false),
      cancelledAt: _parseDate(json['cancelled_at']),
      // Very late: from when the customer may cancel it for a full refund
      // (plan S4); null where the rule does not apply.
      lateCancel: json['late_cancel'] is Map
          ? LateCancelRule.fromJson((json['late_cancel'] as Map).cast<String, dynamic>())
          : null,
      // Until when the driver can be called in the app (docs/ops/in-app-calls.md).
      callsAllowedUntil: _parseDate(json['calls_allowed_until']),
      restaurantLogoUrl: _httpsOnly(json['restaurant_logo_url']),
      restaurantCoverUrl: _httpsOnly(json['restaurant_cover_url']),
      onTime: OnTimePromise.fromJson(json['on_time']),
      // Ordered for later (G-124).
      scheduledFor: _parseDate(json['scheduled_for']),
      // The same time on the restaurant's clock (QA TL-052).
      scheduledLocalDate: local?['date'] as String?,
      scheduledLocalTime: local?['time'] as String?,
      scheduledTimezone: local?['timezone'] as String?,
      isScheduled: json['is_scheduled'] as bool? ?? json['status'] == 'scheduled',
      canCancel: json['can_cancel'] as bool?,
      // The driver's tip and what is paid in all (tracker #54).
      tipCentimes: json['tip_centimes'] as int? ?? 0,
      amountDueCentimes: json['amount_due_centimes'] as int?,
      // Paid from the wallet at checkout, and what is left (docs/ops/wallet.md).
      walletPaidCentimes: json['wallet_paid_centimes'] as int? ?? 0,
      leftToPayCentimes: json['left_to_pay_centimes'] as int?,
      tipCanAddUntil: _parseDate(tip?['can_add_until']),
      tipOptions: tip?['options'] is Map
          ? TipOptions.fromJson((tip!['options'] as Map).cast<String, dynamic>())
          : null,
      // Left at the door, with the driver's photo (feature #41).
      leaveAtDoor: json['leave_at_door'] as bool? ?? false,
      proofPhotoUrl: proof?['photo_url'] as String?,
      leftAtDoor: proof?['left_at_door'] as bool? ?? false,
      // The order's own money (audit G-40): a tip is in it too.
      currency: json['currency'] as String? ?? 'CDF',
      // Other orders on their way at the same time (G-124), from the
      // active-order answer only.
      alsoActive: ((json['also_active'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ActiveOrderRef.fromJson(e.cast<String, dynamic>()))
          .where((r) => r.id.isNotEmpty)
          .toList(growable: false),
      fulfilment: json['fulfilment'] as String? ?? 'delivery',
      adjustments: ((json['adjustments'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => OrderAdjustment.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      // Money agreed back on a problem they reported (QA D8).
      refunds: ((json['refunds'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => DisputeRefund.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
      deliveryFailureMessage: failure?['message'] as String?,
      id: json['id'] as String? ?? '',
      reference: json['reference'] as String? ?? '',
      status: json['status'] as String? ?? '',
      isActive: json['is_active'] as bool? ?? false,
      restaurant: json['restaurant'] as String?,
      branch: json['branch'] as String?,
      branchId: json['branch_id'] as String?,
      firstItem: json['first_item'] as String?,
      itemCount: json['item_count'] as int? ?? 0,
      totalCentimes: json['total_centimes'] as int? ?? 0,
      placedAt: _parseDate(json['placed_at']),
      deliveredAt: _parseDate(json['delivered_at']),
      cancellationReason: json['cancellation_reason'] as String?,
      cancellationCode: json['cancellation_code'] as String?,
      // Mobile money waits for its payment before the restaurant sees it
      // (tracker RM-21; customer app audit P0 item 6).
      awaitingPayment: json['awaiting_payment'] as bool? ?? false,
      paymentMethod: json['payment_method'] as String?,
      paymentDueAt: _parseDate(json['payment_due_at']),
      paidAt: _parseDate(json['paid_at']),
      address: (json['address'] as Map?)?.cast<String, dynamic>(),
      totals: (json['totals'] as Map?) == null
          ? null
          : OrderTotals.fromJson((json['totals'] as Map).cast<String, dynamic>()),
      items: ((json['items'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => OrderLine.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String reference;
  final String status;
  final bool isActive;
  final String? restaurant;
  final String? branch;

  /// The branch it came from, so "Order again" opens the same kitchen.
  final String? branchId;

  /// The main dish, for "Order again".
  final String? firstItem;
  final int itemCount;
  final int totalCentimes;
  final DateTime? placedAt;
  final DateTime? deliveredAt;
  final String? cancellationReason;
  final Map<String, dynamic>? address;
  final OrderTotals? totals;
  final List<OrderLine> items;

  /// 'delivery', or 'pickup' when the customer collects it (audit G-131).
  final String fulfilment;

  /// Items the restaurant took off after the order was placed (audit G-131).
  final List<OrderAdjustment> adjustments;

  /// Money agreed back on problems the customer reported, shown as refund
  /// lines under the total (QA D8).
  final List<DisputeRefund> refunds;

  /// Why the driver could not hand it over, in the reader's language, while
  /// that is being dealt with (audit G-131).
  final String? deliveryFailureMessage;

  /// The time chosen for an order for later (G-124), or null for "now".
  final DateTime? scheduledFor;

  /// The chosen time on the restaurant's clock, as the time picker showed
  /// it (QA TL-052): "2026-12-11", "13:00", "Africa/Kinshasa". Null from an
  /// API that does not send it, or for an order for now.
  final String? scheduledLocalDate;
  final String? scheduledLocalTime;
  final String? scheduledTimezone;

  /// Whether the phone keeps a different clock from the restaurant at the
  /// chosen time - then the time is labelled with the restaurant's city.
  bool get scheduledOnOtherClock {
    final at = scheduledFor;
    final date = scheduledLocalDate;
    final time = scheduledLocalTime;
    if (at == null || date == null || time == null) return false;
    final wall = DateTime.tryParse('${date}T$time:00Z');
    if (wall == null) return false;
    return wall.difference(at.toUtc()) != at.toLocal().timeZoneOffset;
  }

  /// "Kinshasa", from "Africa/Kinshasa".
  String? get scheduledCity => scheduledTimezone?.split('/').last.replaceAll('_', ' ');

  /// Ordered for later and not yet sent to the restaurant.
  final bool isScheduled;

  /// The API's word on whether the customer may still cancel; null from an
  /// API that does not say.
  final bool? canCancel;

  /// The driver's tip (#54): not part of [totalCentimes].
  final int tipCentimes;

  /// What the customer pays in all: the total and a tip chosen at checkout.
  final int? amountDueCentimes;

  /// The part paid from the wallet at checkout (docs/ops/wallet.md).
  final int walletPaidCentimes;

  /// What is left to pay by cash or mobile money once the wallet part is
  /// taken off; null from an API that does not send it.
  final int? leftToPayCentimes;

  /// Until when a tip may still be added after delivery; null when it may not.
  final DateTime? tipCanAddUntil;

  /// What a tip may be for this order.
  final TipOptions? tipOptions;

  /// Asked at checkout to be left at the door (#41).
  final bool leaveAtDoor;

  /// The driver's photo of the order at the door: a private link that works
  /// for a few minutes. Only for an order left at the door.
  final String? proofPhotoUrl;

  /// The driver left the order at the door.
  final bool leftAtDoor;

  /// CDF or USD, the order's own currency.
  final String currency;

  /// Other orders on their way at the same time: an order for later
  /// released while another was being delivered (G-124).
  final List<ActiveOrderRef> alsoActive;

  /// Placed with mobile money and not paid yet: the restaurant does not see
  /// it until it is (customer app audit P0 item 6).
  final bool awaitingPayment;

  /// cash, mpesa, orange_money or airtel_money.
  final String? paymentMethod;

  /// Until when an unpaid order waits for its payment.
  final DateTime? paymentDueAt;

  /// When it was paid, for an order paid up front.
  final DateTime? paidAt;

  /// Why it was cancelled, as a fixed code (customer app audit P0 item 7).
  final String? cancellationCode;

  /// The server's arrival window and whether it is on time, or null.
  final ArrivalWindow? arrival;

  /// The restaurant's slug, for the logo bundled with the app.
  final String? restaurantSlug;

  /// Every status the order went through and when, oldest first (plan T2).
  /// Empty from an API that does not send `status_history`.
  final List<OrderStatusChange> statusHistory;

  /// When it was cancelled, or null.
  final DateTime? cancelledAt;

  /// The late rule on this order (plan S4), or null where it does not apply:
  /// not accepted yet, for later, collected at the counter, or over.
  final LateCancelRule? lateCancel;

  /// The on-time promise for this order, or null when none applies.
  final OnTimePromise? onTime;
  /// Until when the customer may call the order's driver in the app, by the
  /// rule the call endpoint uses (docs/ops/in-app-calls.md). Null when there
  /// is nobody to call: no driver yet, the driver was taken off the order,
  /// or calls are switched off. After delivery or cancellation it is the end
  /// plus 30 minutes, in the past once that is over.
  final DateTime? callsAllowedUntil;

  /// When the order first reached [status]: from [statusHistory], or the
  /// order's own placed, delivered and cancelled times. Null when unknown.
  DateTime? reachedAt(String status) {
    for (final change in statusHistory) {
      if (change.status == status) return change.at;
    }
    return switch (status) {
      'placed' => placedAt,
      'delivered' => deliveredAt,
      'cancelled' => cancelledAt,
      _ => null,
    };
  }

  /// The restaurant's own logo on the server, small (close-out): downloaded
  /// for the iPhone's Live Activity when its card starts. Only https.
  final String? restaurantLogoUrl;

  /// The restaurant's cover photo (or its branch's), for the top of the
  /// tracking screen when the build has no map. Only https.
  final String? restaurantCoverUrl;

  static String? _httpsOnly(Object? value) =>
      value is String && value.startsWith('https://') ? value : null;

  /// Waiting for a payment that can still be made now.
  bool get canPayNow => awaitingPayment && status != 'cancelled' && leftToPay > 0;

  bool get isPickup => fulfilment == 'pickup';

  String? get addressLine => address?['address'] as String?;

  /// What is paid for the order: [amountDueCentimes], or the total from an
  /// API that does not send it.
  int get amountDue => amountDueCentimes ?? totalCentimes;

  /// What is charged by mobile money or collected in cash: [amountDue] less
  /// the part paid from the wallet.
  int get leftToPay => leftToPayCentimes ?? (amountDue - walletPaidCentimes);

  /// Whether the customer can tip the driver now, after delivery.
  bool canTipAt(DateTime now) =>
      tipCentimes == 0 &&
      tipCanAddUntil != null &&
      now.isBefore(tipCanAddUntil!) &&
      (tipOptions?.offered ?? false);
}

/// The late rule on an order (plan S4), from its `late_cancel`: twenty
/// minutes past the time promised, an order the driver has not picked up
/// can be cancelled by the customer for a full refund. Once the driver has
/// it, support helps instead.
@immutable
class LateCancelRule {
  const LateCancelRule({
    required this.opensAt,
    this.promisedBy,
    this.available = false,
    this.supportInstead = false,
    this.refundCentimes = 0,
  });

  /// Null when the time it opens is missing or unreadable: nothing offered.
  static LateCancelRule? fromJson(Map<String, dynamic> json) {
    final opensAt = _parseDate(json['opens_at']);
    if (opensAt == null) return null;
    return LateCancelRule(
      opensAt: opensAt,
      promisedBy: _parseDate(json['promised_by']),
      available: json['available'] == true,
      supportInstead: json['support_instead'] == true,
      refundCentimes: (json['refund_centimes'] as num?)?.toInt() ?? 0,
    );
  }

  /// From when "Cancel and get a refund" is offered.
  final DateTime opensAt;

  /// The time the order was promised for.
  final DateTime? promisedBy;

  /// Whether the server offered the cancel when the order was read.
  final bool available;

  /// Late, but the driver has the order: a support case, not a cancel.
  final bool supportInstead;

  /// What comes back: everything paid up front; nothing for cash.
  final int refundCentimes;

  /// Whether the time has come at [now]: the server said so, or the order
  /// has grown late since it was read. The server checks again on the
  /// locked order when the customer taps.
  bool isLateAt(DateTime now) => available || supportInstead || !now.isBefore(opensAt);
}

/// When an order should reach the customer: a short window ("11:45 – 12:00")
/// from the delivery's own estimate, and whether it is still on time. Worked
/// out by the server so every app shows the same two times; the app never
/// invents one.
@immutable
class ArrivalWindow {
  const ArrivalWindow({required this.from, required this.to, this.status});

  /// Null when either time is missing or unreadable: no window is shown.
  static ArrivalWindow? fromJson(Map<String, dynamic> json) {
    final from = _parseDate(json['from']);
    final to = _parseDate(json['to']);
    if (from == null || to == null) return null;
    final status = json['status'];
    return ArrivalWindow(
      from: from,
      to: to,
      status: status == 'on_time' || status == 'late' ? status as String : null,
    );
  }

  final DateTime from;
  final DateTime to;

  /// 'on_time', 'late', or null when the server did not say.
  final String? status;

  bool get isLate => status == 'late';
  bool get isOnTime => status == 'on_time';
}

/// One status an order reached, and when (plan T2), from the order's
/// `status_history`.
@immutable
class OrderStatusChange {
  const OrderStatusChange({required this.status, required this.at});

  /// Null when the status or the time is missing or unreadable.
  static OrderStatusChange? fromJson(Map<String, dynamic> json) {
    final status = json['status'];
    final at = _parseDate(json['at']);
    if (status is! String || status.isEmpty || at == null) return null;
    return OrderStatusChange(status: status, at: at);
  }

  final String status;
  final DateTime at;
}

/// Another order on its way, named by the active-order answer (G-124).
@immutable
class ActiveOrderRef {
  const ActiveOrderRef({required this.id, required this.reference});

  factory ActiveOrderRef.fromJson(Map<String, dynamic> json) => ActiveOrderRef(
        id: json['id'] as String? ?? '',
        reference: json['reference'] as String? ?? '',
      );

  final String id;
  final String reference;
}

/// Something taken off an order after it was placed (audit G-131).
@immutable
class OrderAdjustment {
  const OrderAdjustment({
    required this.item,
    required this.quantity,
    required this.amountCentimes,
    this.refundDue = false,
  });

  factory OrderAdjustment.fromJson(Map<String, dynamic> json) => OrderAdjustment(
        item: json['item'] as String? ?? '',
        quantity: json['quantity'] as int? ?? 0,
        amountCentimes: json['amount_centimes'] as int? ?? 0,
        refundDue: json['refund_status'] == 'due',
      );

  final String item;
  final int quantity;
  final int amountCentimes;

  /// Paid online: this is owed back. Otherwise the customer pays less.
  final bool refundDue;
}

@immutable
class OrderTotals {
  const OrderTotals({
    required this.subtotalCentimes,
    required this.deliveryFeeCentimes,
    required this.discountCentimes,
    required this.loyaltyPointsRedeemed,
    required this.totalCentimes,
    required this.deliveryFeeBasis,
    this.smallOrderFeeCentimes = 0,
    this.busyFeeCentimes = 0,
    this.taxCentimes = 0,
    this.taxLabel,
    this.taxInclusive = false,
    this.adjustedCentimes = 0,
  });

  factory OrderTotals.fromJson(Map<String, dynamic> json) {
    final tax = json['tax'] is Map ? (json['tax'] as Map).cast<String, dynamic>() : const <String, dynamic>{};

    return OrderTotals(
      subtotalCentimes: json['subtotal_centimes'] as int? ?? 0,
      deliveryFeeCentimes: json['delivery_fee_centimes'] as int? ?? 0,
      discountCentimes: json['discount_centimes'] as int? ?? 0,
      loyaltyPointsRedeemed: json['loyalty_points_redeemed'] as int? ?? 0,
      totalCentimes: json['total_centimes'] as int? ?? 0,
      deliveryFeeBasis: json['delivery_fee_basis'] as String? ?? '',
      smallOrderFeeCentimes: json['small_order_fee_centimes'] as int? ?? 0,
      busyFeeCentimes: json['busy_fee_centimes'] as int? ?? 0,
      taxCentimes: tax['tax_centimes'] as int? ?? 0,
      taxLabel: tax['label'] as String?,
      taxInclusive: tax['inclusive'] as bool? ?? false,
      adjustedCentimes: json['adjusted_centimes'] as int? ?? 0,
    );
  }

  /// Fee rules and tax kept with the order (audit G-115).
  final int smallOrderFeeCentimes;

  /// The busy-time delivery fee paid (tracker G-124).
  final int busyFeeCentimes;
  final int taxCentimes;
  final String? taxLabel;
  final bool taxInclusive;

  /// What came off after ordering because an item ran out (audit G-131).
  final int adjustedCentimes;

  final int subtotalCentimes;
  final int deliveryFeeCentimes;
  final int discountCentimes;
  final int loyaltyPointsRedeemed;
  final int totalCentimes;
  final String deliveryFeeBasis;

  bool get deliveryFeeIsPlaceholder => deliveryFeeBasis.contains('placeholder');
}

@immutable
class OrderLine {
  const OrderLine({
    required this.name,
    required this.quantity,
    required this.unitPriceCentimes,
    required this.lineTotalCentimes,
    this.notes,
    this.modifiers = const [],
    this.itemId,
    this.comboId,
  });

  factory OrderLine.fromJson(Map<String, dynamic> json) => OrderLine(
        itemId: json['item_id'] as String?,
        comboId: json['combo_id'] as String?,
        name: json['name'] as String? ?? '',
        quantity: json['quantity'] as int? ?? 0,
        unitPriceCentimes: json['unit_price_centimes'] as int? ?? 0,
        lineTotalCentimes: json['line_total_centimes'] as int? ?? 0,
        notes: json['notes'] as String?,
        modifiers: ((json['modifiers'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => PricedModifier.fromJson(e.cast<String, dynamic>()))
            .toList(growable: false),
      );

  final String name;
  final int quantity;
  final int unitPriceCentimes;
  final int lineTotalCentimes;
  final String? notes;
  final List<PricedModifier> modifiers;

  /// The menu's dish or meal deal, for "Reorder" (TL-060); null when it has
  /// since been taken off the menu.
  final String? itemId;
  final String? comboId;
}

/// Where the order is, and where the driver carrying it is.
///
/// Every field comes from the backend. The app never advances a stage, invents
/// an ETA or moves a marker on its own: a tracking screen that guesses is one
/// that eventually tells somebody their food is arriving when it is not.
@immutable
class OrderTracking {
  const OrderTracking({
    required this.orderId,
    required this.reference,
    required this.status,
    required this.isActive,
    required this.pollAfterSeconds,
    this.stage,
    this.stageLabel,
    this.dropoffEtaAt,
    this.kitchenEtaAt,
    this.pickupEtaAt,
    this.driverFirstName,
    this.driverVehicleType,
    this.driverVehicleModel,
    this.driverPlate,
    this.driverContact,
    this.driverLat,
    this.driverLng,
    this.driverLocationAt,
    this.pickupLat,
    this.pickupLng,
    this.pickupRestaurant,
    this.pickupAddress,
    this.dropoffLat,
    this.dropoffLng,
    this.dropoffAddress,
    this.deliveryFailureMessage,
    this.deliveredAt,
    this.callsAllowedUntil,
    this.chatAvailable = false,
    this.chatUnread = 0,
  });

  factory OrderTracking.fromJson(Map<String, dynamic> json) {
    final order = (json['order'] as Map?)?.cast<String, dynamic>() ?? const {};
    final delivery = (json['delivery'] as Map?)?.cast<String, dynamic>();
    final driver = (json['driver'] as Map?)?.cast<String, dynamic>();
    final location = (driver?['location'] as Map?)?.cast<String, dynamic>();
    final pickup = (json['pickup'] as Map?)?.cast<String, dynamic>() ?? const {};
    final dropoff = (json['dropoff'] as Map?)?.cast<String, dynamic>() ?? const {};
    final failure = (json['delivery_failure'] as Map?)?.cast<String, dynamic>();
    final chat = (json['chat'] as Map?)?.cast<String, dynamic>();

    return OrderTracking(
      // The driver could not hand it over (plan D2), as the tracking answer
      // says it, so the card shows without waiting for the order to change.
      deliveryFailureMessage: failure?['message'] as String?,
      deliveredAt: _parseDate(order['delivered_at']),
      // As on the order (docs/ops/in-app-calls.md).
      callsAllowedUntil: _parseDate(json['calls_allowed_until']),
      orderId: order['id'] as String? ?? '',
      reference: order['reference'] as String? ?? '',
      status: order['status'] as String? ?? '',
      isActive: order['is_active'] as bool? ?? false,
      pollAfterSeconds: json['poll_after_seconds'] as int? ?? 5,
      stage: delivery?['stage'] as String?,
      stageLabel: delivery?['stage_label'] as String?,
      pickupEtaAt: _parseDate(delivery?['pickup_eta_at']),
      dropoffEtaAt: _parseDate(delivery?['dropoff_eta_at']),
      kitchenEtaAt: _parseDate(order['estimated_arrival_at']),
      driverFirstName: driver?['first_name'] as String?,
      driverVehicleType: driver?['vehicle_type'] as String?,
      driverVehicleModel: driver?['vehicle_model'] as String?,
      driverPlate: driver?['plate'] as String?,
      driverContact: driver?['contact'] as String?,
      driverLat: _toDoubleOrNull(location?['lat']),
      driverLng: _toDoubleOrNull(location?['lng']),
      driverLocationAt: _parseDate(location?['recorded_at']),
      pickupLat: _toDoubleOrNull(pickup['lat']),
      pickupLng: _toDoubleOrNull(pickup['lng']),
      pickupRestaurant: pickup['restaurant'] as String?,
      pickupAddress: pickup['address'] as String?,
      dropoffLat: _toDoubleOrNull(dropoff['lat']),
      dropoffLng: _toDoubleOrNull(dropoff['lng']),
      dropoffAddress: dropoff['address'] as String?,
      chatAvailable: chat?['available'] as bool? ?? false,
      chatUnread: (chat?['unread'] as num?)?.toInt() ?? 0,
    );
  }

  final String orderId;
  final String reference;
  final String status;
  final bool isActive;
  final int pollAfterSeconds;
  final String? stage;
  final String? stageLabel;
  final DateTime? pickupEtaAt;
  final DateTime? dropoffEtaAt;

  /// Before a driver is found: when it should arrive by the kitchen's own
  /// prep time ("accept, ready in 25 minutes"; close-out). The delivery's
  /// estimate wins once there is one.
  final DateTime? kitchenEtaAt;

  /// The best arrival estimate the server gave: the delivery's, else the
  /// kitchen's.
  DateTime? get arrivalEtaAt => dropoffEtaAt ?? kitchenEtaAt;
  final String? driverFirstName;
  final String? driverVehicleType;

  /// The vehicle's model and plate, to recognise it in the street (the
  /// lock-screen card's bottom row). Null when not on file.
  final String? driverVehicleModel;
  final String? driverPlate;

  /// A proxy number when one is configured, and null when it is not. Never the
  /// driver's own number.
  final String? driverContact;

  final double? driverLat;
  final double? driverLng;
  final DateTime? driverLocationAt;
  final double? pickupLat;
  final double? pickupLng;
  final String? pickupRestaurant;

  /// The restaurant's address: where a pickup order is collected (TL-050).
  final String? pickupAddress;
  final double? dropoffLat;
  final double? dropoffLng;
  final String? dropoffAddress;

  /// Why the driver could not hand the order over, in the reader's
  /// language, while that is being dealt with (plan D2). Null otherwise.
  final String? deliveryFailureMessage;

  /// When it was delivered, or null.
  final DateTime? deliveredAt;

  /// Until when the driver can be called in the app; as
  /// [CustomerOrder.callsAllowedUntil].
  final DateTime? callsAllowedUntil;

  /// Whether the chat with the driver can be opened now, and how many of
  /// the driver's messages are unread (the badge). The server decides both.
  final bool chatAvailable;
  final int chatUnread;

  bool get hasDriver => driverFirstName != null;

  /// Only true when the backend actually sent a position. A tracking map with
  /// no fix shows no marker rather than a plausible one.
  bool get hasDriverPosition => driverLat != null && driverLng != null;
}

@immutable
class LoyaltyBalance {
  const LoyaltyBalance({
    required this.points,
    required this.valueCentimes,
    required this.centimesPerPoint,
    this.tierName,
    this.nextTierName,
    this.pointsToNextTier,
    this.programme,
    this.expiringSoonPoints = 0,
    this.expiringSoonOn,
    this.vouchers = const [],
    this.plusMember = false,
    this.plusEndsAt,
    this.challenge,
    this.onTimeRule,
  });

  factory LoyaltyBalance.fromJson(Map<String, dynamic> json) => LoyaltyBalance(
        points: json['points'] as int? ?? 0,
        valueCentimes: json['value_centimes'] as int? ?? 0,
        centimesPerPoint: json['centimes_per_point'] as int? ?? 100,
        tierName: (json['tier'] as Map?)?['name'] as String?,
        nextTierName: (json['next_tier'] as Map?)?['name'] as String?,
        pointsToNextTier: ((json['next_tier'] as Map?)?['points_needed'] as num?)?.toInt(),
        programme: PointsProgramme.fromJson(json['programme']),
        expiringSoonPoints: ((json['expiring_soon'] as Map?)?['points'] as num?)?.toInt() ?? 0,
        expiringSoonOn: _parseDate((json['expiring_soon'] as Map?)?['first_on']),
        vouchers: [
          for (final row in ((json['vouchers'] as List?) ?? const []))
            ?RewardVoucherInfo.fromJson(row),
        ],
        plusMember: (json['plus'] as Map?)?['member'] == true,
        plusEndsAt: _parseDate((json['plus'] as Map?)?['ends_at']),
        challenge: OrderChallengeProgress.fromJson(json['challenge']),
        onTimeRule: OnTimeRule.fromJson(json['on_time']),
      );

  /// The on-time promise rule, for checkout; null when it is off.
  final OnTimeRule? onTimeRule;

  /// This month's order challenge, when it is on; null otherwise.
  final OrderChallengeProgress? challenge;

  final int points;
  final int valueCentimes;
  final int centimesPerPoint;

  /// The customer's tier, in their language (G-127): the one name used
  /// for their membership everywhere (TL-039).
  final String? tierName;

  /// The tier above, and the points still needed for it; null at the top.
  final String? nextTierName;
  final int? pointsToNextTier;

  /// The points rules (TastyLife Plus package); null on an older API.
  final PointsProgramme? programme;

  /// Points that run out soon, and the first date (points rules, expiry).
  final int expiringSoonPoints;
  final DateTime? expiringSoonOn;

  /// Free-delivery vouchers bought with points, not used yet.
  final List<RewardVoucherInfo> vouchers;

  /// TastyLife Plus, for the badge.
  final bool plusMember;
  final DateTime? plusEndsAt;
}

/// The monthly order challenge (points rules): delivered orders this month,
/// the milestones and the next one. Null when it is off.
@immutable
class OrderChallengeProgress {
  const OrderChallengeProgress({required this.delivered, required this.milestones, this.endsAt, this.next});

  static OrderChallengeProgress? fromJson(Object? raw) {
    if (raw is! Map || raw['enabled'] != true) return null;
    final milestones = [
      for (final m in ((raw['milestones'] as List?) ?? const []).whereType<Map>())
        (orders: (m['orders'] as num?)?.toInt() ?? 0, points: (m['points'] as num?)?.toInt() ?? 0, reached: m['reached'] == true),
    ].where((m) => m.orders > 0).toList(growable: false);
    if (milestones.isEmpty) return null;
    final next = raw['next'] is Map ? raw['next'] as Map : null;
    return OrderChallengeProgress(
      delivered: (raw['delivered'] as num?)?.toInt() ?? 0,
      milestones: milestones,
      endsAt: _parseDate(raw['ends_at']),
      next: next == null
          ? null
          : (
              orders: (next['orders'] as num?)?.toInt() ?? 0,
              points: (next['points'] as num?)?.toInt() ?? 0,
              ordersLeft: (next['orders_left'] as num?)?.toInt() ?? 0,
            ),
    );
  }

  final int delivered;
  final List<({int orders, int points, bool reached})> milestones;
  final DateTime? endsAt;

  /// The next milestone not reached yet; null once all are.
  final ({int orders, int points, int ordersLeft})? next;
}

@immutable
class LoyaltyEntry {
  const LoyaltyEntry({
    required this.id,
    required this.reason,
    required this.points,
    this.note,
    this.orderReference,
    this.occurredAt,
    this.goodwillReason,
  });

  factory LoyaltyEntry.fromJson(Map<String, dynamic> json) => LoyaltyEntry(
        id: json['id'] as String? ?? '',
        reason: json['reason'] as String? ?? '',
        points: json['points'] as int? ?? 0,
        note: json['note'] as String?,
        goodwillReason: json['goodwill_reason'] as String?,
        orderReference: json['order_reference'] as String?,
        occurredAt: _parseDate(json['occurred_at']),
      );

  final String id;
  final String reason;
  final int points;
  final String? note;
  final String? orderReference;
  final DateTime? occurredAt;

  /// Why support gave goodwill points (plan S5): late_order, missing_item,
  /// wrong_item, quality or other. Null on other lines, and on goodwill given
  /// before the reason was recorded.
  final String? goodwillReason;

  bool get isCredit => points >= 0;
}

/// A discount code the customer can use now, from "My codes" (plan A2).
///
/// The server has already checked it with checkout's own rule; checkout
/// prices it again when it is used.
@immutable
class MyDiscountCode {
  const MyDiscountCode({
    required this.code,
    required this.label,
    this.currency = 'CDF',
    this.minSubtotalMinor = 0,
    this.endsAt,
    this.firstOrderOnly = false,
    this.restaurantId,
    this.restaurantName,
    this.city,
    this.forYou = false,
    this.appliesToBag,
    this.bagMessage,
  });

  factory MyDiscountCode.fromJson(Map<String, dynamic> json) {
    final conditions = (json['conditions'] as Map?)?.cast<String, dynamic>() ?? const {};
    final restaurant = (conditions['restaurant'] as Map?)?.cast<String, dynamic>();

    return MyDiscountCode(
      code: json['code'] as String? ?? '',
      label: json['label'] as String? ?? '',
      currency: json['currency'] as String? ?? 'CDF',
      minSubtotalMinor: conditions['min_subtotal_minor'] as int? ?? 0,
      endsAt: _parseDate(conditions['ends_at']),
      firstOrderOnly: conditions['first_order_only'] as bool? ?? false,
      restaurantId: restaurant?['id'] as String?,
      restaurantName: restaurant?['name'] as String?,
      city: conditions['city'] as String?,
      forYou: json['for_you'] as bool? ?? false,
      appliesToBag: json['applies_to_bag'] as bool?,
      bagMessage: json['bag_message'] as String?,
    );
  }

  final String code;

  /// "10% off", "5 000 FC off", in the reader's language, from the server.
  final String label;

  /// The currency of [minSubtotalMinor].
  final String currency;

  /// The smallest food total it works on; 0 for none.
  final int minSubtotalMinor;

  /// When it stops working; null for no end.
  final DateTime? endsAt;

  final bool firstOrderOnly;

  /// Only at this restaurant, when set.
  final String? restaurantId;
  final String? restaurantName;

  /// Only in this city, when set.
  final String? city;

  /// Given to this customer by TastyLife, rather than listed for everyone.
  final bool forYou;

  /// Whether it works for the bag's restaurant: null when the list was asked
  /// without a bag.
  final bool? appliesToBag;

  /// Why it does not work for the bag, as checkout would say it.
  final String? bagMessage;
}

/// One page of a paginated list, with the cursor the backend returned.
@immutable
class Paged<T> {
  const Paged({required this.items, required this.page, required this.perPage, this.total});

  final List<T> items;
  final int page;
  final int perPage;
  final int? total;

  bool get hasMore => total != null && page * perPage < total!;
}

DateTime? _parseDate(Object? value) {
  if (value is! String || value.isEmpty) return null;
  return DateTime.tryParse(value)?.toLocal();
}

double? _toDoubleOrNull(Object? value) {
  if (value is num) return value.toDouble();
  if (value is String) return double.tryParse(value);
  return null;
}


/// The on-time promise as checkout shows it: late by more than
/// [lateMinutes] after the promised time, [points] are added by themselves.
class OnTimeRule {
  const OnTimeRule({required this.lateMinutes, required this.points});

  /// Null when the promise is off or the answer has none.
  static OnTimeRule? fromJson(Object? raw) {
    if (raw is! Map || raw['enabled'] != true) return null;
    final points = (raw['points'] as num?)?.toInt() ?? 0;
    if (points <= 0) return null;
    return OnTimeRule(lateMinutes: (raw['late_minutes'] as num?)?.toInt() ?? 15, points: points);
  }

  final int lateMinutes;
  final int points;
}

/// The on-time promise of one order: after [lateAfter] the customer gets
/// [points]. [onTime] is null until it is delivered; [credited] once the
/// points were given.
class OnTimePromise {
  const OnTimePromise({required this.lateAfter, required this.points, this.onTime, this.credited = false});

  static OnTimePromise? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final lateAfter = DateTime.tryParse((raw['late_after'] as String?) ?? '');
    if (lateAfter == null) return null;
    return OnTimePromise(
      lateAfter: lateAfter,
      points: (raw['points'] as num?)?.toInt() ?? 0,
      onTime: raw['on_time'] is bool ? raw['on_time'] as bool : null,
      credited: raw['credited'] == true,
    );
  }

  final DateTime lateAfter;
  final int points;
  final bool? onTime;
  final bool credited;
}
