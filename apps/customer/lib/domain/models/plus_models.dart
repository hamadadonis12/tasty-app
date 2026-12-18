import 'package:flutter/foundation.dart';

/// The points rules, as `GET /customer/loyalty` sends them under
/// `programme` (TastyLife Plus package): the Points page's "How to earn"
/// and "What points buy". Null on an older API that sends none.
@immutable
class PointsProgramme {
  const PointsProgramme({
    this.enabled = true,
    this.pointsPer1000Fc = 10,
    this.pointValueCentimes = 100,
    this.plusMultiplierPercent = 100,
    this.expiryMonths = 0,
    this.maxPointsPerOrder,
    this.maxShareOfFoodPercent = 100,
    this.redeemOptions = const [],
  });

  static PointsProgramme? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final json = raw.cast<String, dynamic>();
    return PointsProgramme(
      enabled: json['enabled'] != false,
      pointsPer1000Fc: (json['points_per_1000_fc'] as num?)?.toInt() ?? 10,
      pointValueCentimes: (json['point_value_centimes'] as num?)?.toInt() ?? 100,
      plusMultiplierPercent: (json['plus_multiplier_percent'] as num?)?.toInt() ?? 100,
      expiryMonths: (json['expiry_months'] as num?)?.toInt() ?? 0,
      maxPointsPerOrder: (json['max_points_per_order'] as num?)?.toInt(),
      maxShareOfFoodPercent: (json['max_share_of_food_percent'] as num?)?.toInt() ?? 100,
      redeemOptions: [
        for (final row in ((json['redeem_options'] as List?) ?? const []).whereType<Map>())
          ?RedeemOption.fromJson(row.cast<String, dynamic>()),
      ],
    );
  }

  /// False: points are paused, neither earned nor spent.
  final bool enabled;
  final int pointsPer1000Fc;

  /// What one point takes off, in centimes of francs.
  final int pointValueCentimes;

  /// Earning for a Plus member, in percent (200 = twice the points).
  final int plusMultiplierPercent;

  /// 0: points never expire.
  final int expiryMonths;
  final int? maxPointsPerOrder;
  final int maxShareOfFoodPercent;
  final List<RedeemOption> redeemOptions;
}

/// One thing points buy: money off at checkout, or a free-delivery voucher.
@immutable
class RedeemOption {
  const RedeemOption({required this.kind, required this.points, this.valueCentimes, this.validDays});

  static RedeemOption? fromJson(Map<String, dynamic> json) {
    final kind = json['kind'];
    final points = (json['points'] as num?)?.toInt();
    if (kind is! String || points == null || points <= 0) return null;
    return RedeemOption(
      kind: kind,
      points: points,
      valueCentimes: (json['value_centimes'] as num?)?.toInt(),
      validDays: (json['valid_days'] as num?)?.toInt(),
    );
  }

  /// 'discount' or 'free_delivery_voucher'.
  final String kind;
  final int points;
  final int? valueCentimes;
  final int? validDays;

  bool get isVoucher => kind == 'free_delivery_voucher';
}

/// A free-delivery voucher bought with points, not used yet.
@immutable
class RewardVoucherInfo {
  const RewardVoucherInfo({required this.id, this.expiresAt});

  static RewardVoucherInfo? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final id = raw['id'];
    if (id is! String || id.isEmpty) return null;
    return RewardVoucherInfo(id: id, expiresAt: DateTime.tryParse(raw['expires_at'] as String? ?? '')?.toLocal());
  }

  final String id;
  final DateTime? expiresAt;
}

/// A TastyLife Plus plan, in the customer's language (`GET /customer/plus`).
@immutable
class PlusPlanInfo {
  const PlusPlanInfo({
    required this.id,
    required this.name,
    required this.priceMinor,
    required this.periodDays,
    this.currency = 'CDF',
    this.description = '',
    this.freeDelivery = false,
    this.freeDeliveryMinOrderMinor,
    this.freeDeliveriesPerMonth,
    this.limitedArea = false,
    this.pointsMultiplierPercent = 100,
    this.otherPerks,
  });

  static PlusPlanInfo? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final json = raw.cast<String, dynamic>();
    final id = json['id'];
    if (id is! String || id.isEmpty) return null;
    final benefits = (json['benefits'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final perks = benefits['other_perks'];
    return PlusPlanInfo(
      id: id,
      name: json['name'] as String? ?? '',
      description: json['description'] as String? ?? '',
      priceMinor: (json['price_minor'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      periodDays: (json['period_days'] as num?)?.toInt() ?? 30,
      freeDelivery: benefits['free_delivery'] == true,
      freeDeliveryMinOrderMinor: (benefits['free_delivery_min_order_minor'] as num?)?.toInt(),
      freeDeliveriesPerMonth: (benefits['free_deliveries_per_month'] as num?)?.toInt(),
      limitedArea: benefits['free_delivery_limited_area'] == true,
      pointsMultiplierPercent: (benefits['points_multiplier_percent'] as num?)?.toInt() ?? 100,
      otherPerks: perks is String && perks.trim().isNotEmpty ? perks.trim() : null,
    );
  }

  final String id;
  final String name;
  final String description;
  final int priceMinor;
  final String currency;
  final int periodDays;
  final bool freeDelivery;
  final int? freeDeliveryMinOrderMinor;

  /// Null: no monthly limit.
  final int? freeDeliveriesPerMonth;

  /// Free delivery only in some cities or zones.
  final bool limitedArea;
  final int pointsMultiplierPercent;
  final String? otherPerks;
}

/// The customer's own membership.
@immutable
class PlusSubscriptionInfo {
  const PlusSubscriptionInfo({
    required this.id,
    required this.status,
    required this.source,
    this.planName,
    this.startsAt,
    this.endsAt,
    this.cancelled = false,
    this.renews = false,
    this.freeDeliveriesUsedThisMonth = 0,
  });

  static PlusSubscriptionInfo? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final json = raw.cast<String, dynamic>();
    final id = json['id'];
    if (id is! String || id.isEmpty) return null;
    return PlusSubscriptionInfo(
      id: id,
      status: json['status'] as String? ?? '',
      source: json['source'] as String? ?? 'paid',
      planName: (json['plan'] as Map?)?['name'] as String?,
      startsAt: DateTime.tryParse(json['starts_at'] as String? ?? '')?.toLocal(),
      endsAt: DateTime.tryParse(json['ends_at'] as String? ?? '')?.toLocal(),
      cancelled: json['cancelled'] == true,
      renews: json['renews'] == true,
      freeDeliveriesUsedThisMonth: (json['free_deliveries_used_this_month'] as num?)?.toInt() ?? 0,
    );
  }

  final String id;

  /// 'active' or 'pending_payment'.
  final String status;

  /// 'paid', 'trial' or 'gift'.
  final String source;
  final String? planName;
  final DateTime? startsAt;
  final DateTime? endsAt;

  /// Cancelled: runs until [endsAt], then ends.
  final bool cancelled;

  /// The next period will be asked for at [endsAt].
  final bool renews;
  final int freeDeliveriesUsedThisMonth;

  bool get isActive => status == 'active';
  bool get isWaitingForPayment => status == 'pending_payment';
}

/// Everything the Plus page shows (`GET /customer/plus`).
@immutable
class PlusOverview {
  const PlusOverview({this.plans = const [], this.subscription, this.paymentsAvailable = false, this.methods = const [], this.trialDays = 0});

  factory PlusOverview.fromJson(Map<String, dynamic> json) {
    final payments = (json['payments'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final trial = (json['trial'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final days = trial['days'];
    return PlusOverview(
      plans: [
        for (final row in ((json['plans'] as List?) ?? const []))
          ?PlusPlanInfo.fromJson(row),
      ],
      subscription: PlusSubscriptionInfo.fromJson(json['subscription']),
      paymentsAvailable: payments['available'] == true,
      methods: ((payments['methods'] as List?) ?? const []).whereType<String>().toList(growable: false),
      // Days of the free trial this customer can start now; 0 = none.
      trialDays: trial['available'] == true && days is int && days > 0 ? days : 0,
    );
  }

  final List<PlusPlanInfo> plans;
  final PlusSubscriptionInfo? subscription;

  /// False: "Coming soon" instead of a pay button.
  final bool paymentsAvailable;

  /// The mobile-money networks that can be used ('mpesa', 'orange_money', 'airtel_money').
  final List<String> methods;

  /// Days of free Plus this customer can start once; 0 when not offered.
  final int trialDays;

  bool get isMember => subscription?.isActive ?? false;
}

/// TastyLife Plus at checkout (`plus` on `POST /customer/cart/validate`).
@immutable
class PlusCheckout {
  const PlusCheckout({
    this.member = false,
    this.applied = false,
    this.savingCentimes = 0,
    this.reason,
    this.freeDeliveriesLeft,
    this.wouldSaveCentimes = 0,
  });

  static PlusCheckout? fromJson(Object? raw) {
    if (raw is! Map) return null;
    return PlusCheckout(
      member: raw['member'] == true,
      applied: raw['applied'] == true,
      savingCentimes: (raw['saving_centimes'] as num?)?.toInt() ?? 0,
      reason: raw['reason'] as String?,
      freeDeliveriesLeft: (raw['free_deliveries_left'] as num?)?.toInt(),
      wouldSaveCentimes: (raw['would_save_centimes'] as num?)?.toInt() ?? 0,
    );
  }

  final bool member;
  final bool applied;

  /// What free delivery took off this order (part of the amount to pay).
  final int savingCentimes;

  /// Why it does not apply for a member: 'pickup', 'not_in_area',
  /// 'below_minimum', 'monthly_limit', 'no_fee', 'not_in_plan'.
  final String? reason;
  final int? freeDeliveriesLeft;

  /// For somebody who is not a member: what Plus would have saved.
  final int wouldSaveCentimes;
}
