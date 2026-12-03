import 'package:flutter/foundation.dart';

/// A help article, already in the customer's language (audit G-129).
@immutable
class HelpArticle {
  const HelpArticle({
    required this.id,
    required this.category,
    required this.title,
    required this.body,
  });

  factory HelpArticle.fromJson(Map<String, dynamic> json) {
    return HelpArticle(
      id: json['id'] as String? ?? '',
      category: json['category'] as String? ?? 'other',
      title: json['title'] as String? ?? '',
      body: json['body'] as String? ?? '',
    );
  }

  final String id;
  final String category;
  final String title;
  final String body;
}

/// Whether an order can still be rated, and the rating if it was (G-111).
@immutable
class OrderRatingState {
  const OrderRatingState({required this.rateable, this.restaurantScore, this.driverScore, this.comment});

  factory OrderRatingState.fromJson(Map<String, dynamic> json) {
    final rating = (json['rating'] as Map?)?.cast<String, dynamic>();

    return OrderRatingState(
      rateable: json['rateable'] as bool? ?? false,
      restaurantScore: (rating?['restaurant_score'] as num?)?.toInt(),
      driverScore: (rating?['driver_score'] as num?)?.toInt(),
      comment: rating?['comment'] as String?,
    );
  }

  final bool rateable;
  final int? restaurantScore;
  final int? driverScore;
  final String? comment;

  bool get rated => restaurantScore != null;
}

/// The customer's referral code, their tier, and how far to the next
/// (audit G-127).
@immutable
class ReferralStatus {
  const ReferralStatus({
    required this.code,
    required this.rewardPoints,
    required this.invited,
    required this.rewarded,
    required this.referredByCode,
    required this.tierName,
    this.nextTierName,
    this.pointsToNextTier,
  });

  factory ReferralStatus.fromJson(Map<String, dynamic> json) {
    final tier = (json['tier'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    final next = (json['next_tier'] as Map?)?.cast<String, dynamic>();

    return ReferralStatus(
      code: json['code'] as String? ?? '',
      rewardPoints: (json['reward_points'] as num?)?.toInt() ?? 0,
      invited: (json['invited'] as num?)?.toInt() ?? 0,
      rewarded: (json['rewarded'] as num?)?.toInt() ?? 0,
      referredByCode: json['referred_by_code'] as bool? ?? false,
      tierName: tier['name'] as String? ?? '',
      nextTierName: next?['name'] as String?,
      pointsToNextTier: (next?['points_needed'] as num?)?.toInt(),
    );
  }

  final String code;
  final int rewardPoints;
  final int invited;
  final int rewarded;
  final bool referredByCode;
  final String tierName;
  final String? nextTierName;
  final int? pointsToNextTier;
}
