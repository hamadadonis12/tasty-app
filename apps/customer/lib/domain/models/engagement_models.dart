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

/// One message in a request to support: the customer's own, or support's
/// reply (TL-011).
@immutable
class SupportMessage {
  const SupportMessage({required this.fromSupport, required this.body, this.at});

  factory SupportMessage.fromJson(Map<String, dynamic> json) => SupportMessage(
        fromSupport: json['from'] == 'support',
        body: json['body'] as String? ?? '',
        at: DateTime.tryParse(json['at'] as String? ?? '')?.toLocal(),
      );

  final bool fromSupport;
  final String body;
  final DateTime? at;
}

/// A request the customer sent to support, with its reference and, once
/// loaded on its own, the conversation (TL-011).
@immutable
class SupportRequest {
  const SupportRequest({
    required this.id,
    required this.reference,
    required this.topic,
    required this.status,
    this.message,
    this.orderId,
    this.orderReference,
    this.restaurant,
    this.replies = 0,
    this.openedAt,
    this.messages = const [],
  });

  factory SupportRequest.fromJson(Map<String, dynamic> json) {
    final order = (json['order'] as Map?)?.cast<String, dynamic>();

    return SupportRequest(
      id: json['id'] as String? ?? '',
      reference: json['reference'] as String? ?? '',
      topic: json['topic'] as String? ?? 'other',
      status: json['status'] as String? ?? 'open',
      message: json['message'] as String?,
      orderId: order?['id'] as String?,
      orderReference: order?['reference'] as String?,
      restaurant: order?['restaurant'] as String?,
      replies: (json['replies'] as num?)?.toInt() ?? 0,
      openedAt: DateTime.tryParse(json['opened_at'] as String? ?? '')?.toLocal(),
      messages: ((json['messages'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => SupportMessage.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String reference;

  /// order_late, order_wrong, payment, account or other.
  final String topic;

  /// open, acknowledged (support is on it) or resolved.
  final String status;
  final String? message;
  final String? orderId;
  final String? orderReference;
  final String? restaurant;

  /// How many times support has answered.
  final int replies;
  final DateTime? openedAt;
  final List<SupportMessage> messages;

  bool get isClosed => status == 'resolved';
}

/// What the customer eats, or does not, saved with the account (TL-005).
/// Codes; the choices come with their words, in the customer's language.
@immutable
class DietaryPreferences {
  const DietaryPreferences({
    this.dietary = const {},
    this.allergens = const {},
    this.dietaryOptions = const [],
    this.allergenOptions = const [],
  });

  factory DietaryPreferences.fromJson(Map<String, dynamic> json) {
    final options = (json['options'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
    List<(String, String)> pairs(Object? raw) => ((raw as List?) ?? const [])
        .whereType<Map>()
        .map((e) => (e['code'] as String? ?? '', e['label'] as String? ?? ''))
        .where((p) => p.$1.isNotEmpty)
        .toList(growable: false);

    return DietaryPreferences(
      dietary: ((json['dietary'] as List?) ?? const []).whereType<String>().toSet(),
      allergens: ((json['allergens'] as List?) ?? const []).whereType<String>().toSet(),
      dietaryOptions: pairs(options['dietary']),
      allergenOptions: pairs(options['allergens']),
    );
  }

  final Set<String> dietary;
  final Set<String> allergens;

  /// (code, words) for each choice.
  final List<(String, String)> dietaryOptions;
  final List<(String, String)> allergenOptions;

  bool get isEmpty => dietary.isEmpty && allergens.isEmpty;

  /// Whether a dish with these marks (allergen and dietary codes) fits.
  ///
  /// A dish must be marked for what the customer needs (halal, vegetarian,
  /// gluten-free) and must not carry what they avoid (an allergen, pork,
  /// alcohol, heat). A dish nobody has marked fits only the "avoid" rules:
  /// the restaurant has not said it is halal, so it is not shown as halal.
  bool fits(List<String> marks) {
    final has = marks.toSet();
    if (allergens.any(has.contains)) return false;
    for (final need in dietary) {
      final ok = switch (need) {
        'vegetarian' => has.contains('vegetarian') || has.contains('vegan'),
        'vegan' => has.contains('vegan'),
        'halal' => has.contains('halal'),
        'gluten_free' => has.contains('gluten_free'),
        'no_pork' => !has.contains('contains_pork'),
        'no_alcohol' => !has.contains('contains_alcohol'),
        'not_spicy' => !has.contains('spicy'),
        _ => true,
      };
      if (!ok) return false;
    }
    return true;
  }
}
