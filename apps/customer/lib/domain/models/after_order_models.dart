import 'package:flutter/foundation.dart';

import 'engagement_models.dart';

/// What happens after ordering (plan package 3): a problem reported on an
/// order, help asked about one, and how far the customer is from their next
/// tier.

/// A problem the customer reported on an order (plan S2, S3), as
/// `GET /customer/disputes` and `POST /customer/orders/{order}/disputes`
/// describe it. The reason and status are codes; the screens word them.
@immutable
class OrderDispute {
  const OrderDispute({
    required this.id,
    required this.reasonCode,
    required this.status,
    this.orderReference,
    this.reason,
    this.resolutionCode,
    this.createdAt,
    this.caseReference,
    this.replyBy,
    this.photos = const [],
    this.refund,
  });

  factory OrderDispute.fromJson(Map<String, dynamic> json) => OrderDispute(
        id: json['id'] as String? ?? '',
        orderReference: json['order_reference'] as String?,
        reasonCode: json['reason_code'] as String? ?? 'other',
        reason: json['reason'] as String?,
        status: json['status'] as String? ?? 'open',
        resolutionCode: json['resolution_code'] as String?,
        createdAt: DateTime.tryParse(json['created_at'] as String? ?? '')?.toLocal(),
        caseReference: json['case_reference'] as String?,
        replyBy: DateTime.tryParse(json['reply_by'] as String? ?? '')?.toLocal(),
        photos: ((json['photos'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => DisputePhotoLink.fromJson(e.cast<String, dynamic>()))
            .toList(growable: false),
        refund: json['refund'] is Map ? DisputeRefund.fromJson((json['refund'] as Map).cast<String, dynamic>()) : null,
      );

  final String id;
  final String? orderReference;

  /// missing_items, wrong_items, quality, late_delivery, not_delivered,
  /// overcharged or other.
  final String reasonCode;

  /// The reason in the customer's language, from the server.
  final String? reason;

  /// open, investigating, resolved or rejected.
  final String status;

  /// refund_customer, credit_restaurant or no_action, once resolved.
  final String? resolutionCode;
  final DateTime? createdAt;

  /// The support case's own reference (plan S2), when the server opened one.
  final String? caseReference;

  /// When support answers by, while nobody has answered yet (plan S2).
  final DateTime? replyBy;

  /// The photos sent with the report; their links last a few minutes.
  final List<DisputePhotoLink> photos;

  /// The money agreed back once settled, and how it reaches the customer
  /// (QA D8); null while open or when nothing is given back.
  final DisputeRefund? refund;

  bool get isClosed => status == 'resolved' || status == 'rejected';
}

/// Money agreed back on a reported problem (QA D8), as the API's `refund`
/// on a report and each of an order's `refunds` describe it.
@immutable
class DisputeRefund {
  const DisputeRefund({
    required this.amountMinor,
    required this.currency,
    required this.route,
    this.points,
    this.agreedAt,
    this.expectedBy,
    this.paidBackAt,
  });

  /// From a report's `refund` (amount_minor) or an order's `refunds` entry
  /// (amount_centimes).
  factory DisputeRefund.fromJson(Map<String, dynamic> json) => DisputeRefund(
        amountMinor: (json['amount_minor'] as num?)?.toInt() ?? (json['amount_centimes'] as num?)?.toInt() ?? 0,
        currency: json['currency'] as String? ?? 'CDF',
        route: json['route'] as String? ?? '',
        points: (json['points'] as num?)?.toInt(),
        agreedAt: DateTime.tryParse(json['agreed_at'] as String? ?? '')?.toLocal(),
        expectedBy: DateTime.tryParse(json['expected_by'] as String? ?? '')?.toLocal(),
        paidBackAt: DateTime.tryParse(json['paid_back_at'] as String? ?? '')?.toLocal(),
      );

  final int amountMinor;
  final String currency;

  /// points (already in their account), mobile_money (back to the account
  /// they paid with) or support_pays (they paid cash: support calls them
  /// and sends it by mobile money).
  final String route;

  /// Points added, when the automatic rules made it good in points.
  final int? points;
  final DateTime? agreedAt;

  /// By when the money should be with them; null for points.
  final DateTime? expectedBy;

  /// When the provider finished giving it back.
  final DateTime? paidBackAt;
}

/// A photo sent with a reported problem (plan S2). The link is short-lived
/// and signed; a photo removed after the retention period has no link.
@immutable
class DisputePhotoLink {
  const DisputePhotoLink({required this.id, this.url, this.expiresAt, this.removed = false});

  factory DisputePhotoLink.fromJson(Map<String, dynamic> json) => DisputePhotoLink(
        id: json['id'] as String? ?? '',
        url: json['url'] as String?,
        expiresAt: DateTime.tryParse(json['expires_at'] as String? ?? '')?.toLocal(),
        removed: json['removed'] == true,
      );

  final String id;
  final String? url;
  final DateTime? expiresAt;
  final bool removed;
}

/// The answer to "Get help" on an order (`POST /customer/orders/{order}/help`):
/// the case's reference and the time support answers by.
@immutable
class OrderHelpCase {
  const OrderHelpCase({required this.reference, this.status, this.respondBy});

  factory OrderHelpCase.fromJson(Map<String, dynamic> json) => OrderHelpCase(
        reference: json['reference'] as String? ?? '',
        status: json['status'] as String?,
        respondBy: DateTime.tryParse(json['respond_by'] as String? ?? '')?.toLocal(),
      );

  final String reference;
  final String? status;
  final DateTime? respondBy;
}

/// Where the customer stands between their tier and the next (plan A1), from
/// the `tier` and `next_tier` of `GET /customer/referral`.
@immutable
class TierProgress {
  const TierProgress({
    required this.tierName,
    this.tierMinPoints,
    this.nextTierName,
    this.nextTierMinPoints,
    this.pointsNeeded,
  });

  factory TierProgress.fromJson(Map<String, dynamic> json) {
    final tier = (json['tier'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final next = (json['next_tier'] as Map?)?.cast<String, dynamic>();

    return TierProgress(
      tierName: tier['name'] as String? ?? '',
      tierMinPoints: (tier['min_points'] as num?)?.toInt(),
      nextTierName: next?['name'] as String?,
      nextTierMinPoints: (next?['min_points'] as num?)?.toInt(),
      pointsNeeded: (next?['points_needed'] as num?)?.toInt(),
    );
  }

  final String tierName;
  final int? tierMinPoints;
  final String? nextTierName;
  final int? nextTierMinPoints;
  final int? pointsNeeded;

  /// At the top tier: nothing further to reach.
  bool get isTop => nextTierName == null;

  /// How far from this tier to the next, 0 to 1. Null when the API did not
  /// send the thresholds: then no bar is drawn rather than a guessed one.
  double? get fraction {
    final from = tierMinPoints;
    final to = nextTierMinPoints;
    final needed = pointsNeeded;
    if (isTop) return 1;
    if (from == null || to == null || needed == null || to <= from) return null;
    final earned = to - needed;
    return ((earned - from) / (to - from)).clamp(0.0, 1.0).toDouble();
  }
}

/// The referral card's answer with the tier thresholds in it.
@immutable
class ReferralWithTiers {
  const ReferralWithTiers({required this.status, required this.tiers});

  final ReferralStatus status;
  final TierProgress tiers;
}
