import 'package:flutter/foundation.dart';

/// What follows an order (package "After ordering"): rating the food and
/// the driver with quick tags, and reporting a problem with the order.

/// A quick tag on the rating screen ("Arrived hot", "Late"), in the
/// customer's language, from the API.
@immutable
class RatingTag {
  const RatingTag({required this.code, required this.label, required this.positive});

  factory RatingTag.fromJson(Map<String, dynamic> json) => RatingTag(
        code: json['code'] as String? ?? '',
        label: json['label'] as String? ?? '',
        positive: json['positive'] as bool? ?? true,
      );

  final String code;
  final String label;

  /// Praise rather than a complaint: offered for good scores, the others
  /// for low ones.
  final bool positive;

  static List<RatingTag> listFrom(Object? raw) => raw is List
      ? raw.whereType<Map>().map((e) => RatingTag.fromJson(e.cast<String, dynamic>())).where((t) => t.code.isNotEmpty).toList(growable: false)
      : const [];
}

/// The rating screen as the server sees it for one order.
@immutable
class RatingScreen {
  const RatingScreen({
    required this.rateable,
    this.prompt = false,
    this.driverRateable = false,
    this.restaurantTags = const [],
    this.driverTags = const [],
    this.restaurantScore,
    this.driverScore,
  });

  factory RatingScreen.fromJson(Map<String, dynamic> json) {
    final tags = (json['tags'] as Map?)?.cast<String, dynamic>() ?? const {};
    final rating = (json['rating'] as Map?)?.cast<String, dynamic>();

    return RatingScreen(
      rateable: json['rateable'] as bool? ?? false,
      prompt: json['prompt'] as bool? ?? false,
      driverRateable: json['driver_rateable'] as bool? ?? false,
      restaurantTags: RatingTag.listFrom(tags['restaurant']),
      driverTags: RatingTag.listFrom(tags['driver']),
      restaurantScore: (rating?['restaurant_score'] as num?)?.toInt(),
      driverScore: (rating?['driver_score'] as num?)?.toInt(),
    );
  }

  /// Can still be rated (delivered, not rated, within the time allowed).
  final bool rateable;

  /// Show the screen on its own, once: right after delivery or the next
  /// time the app opens. The order page offers it after that.
  final bool prompt;

  /// A driver delivered it, so there is someone to rate.
  final bool driverRateable;
  final List<RatingTag> restaurantTags;
  final List<RatingTag> driverTags;
  final int? restaurantScore;
  final int? driverScore;

  bool get rated => restaurantScore != null;
}

/// The kinds of problem a customer can report from an order.
enum ProblemReason {
  missingItems('missing_items', needsItems: true),
  wrongItems('wrong_items', needsItems: true),
  lateDelivery('late_delivery'),
  notDelivered('not_delivered'),
  overcharged('overcharged'),
  quality('quality', needsItems: true);

  const ProblemReason(this.code, {this.needsItems = false});

  /// The API's reason_code.
  final String code;

  /// The problem is about some of the dishes: the customer picks which.
  final bool needsItems;
}

/// What happened to a problem just reported: settled at once ('points' or
/// 'refund', with the amount), or a case for a person ('case', with when
/// to expect an answer). [message] is the server's sentence, shown as it is.
@immutable
class ProblemResult {
  const ProblemResult({
    required this.disputeId,
    required this.outcome,
    required this.message,
    this.amountMinor,
    this.points,
    this.respondBy,
  });

  factory ProblemResult.fromJson(Map<String, dynamic> json) {
    final result = (json['result'] as Map?)?.cast<String, dynamic>() ?? const {};

    return ProblemResult(
      disputeId: json['id'] as String? ?? '',
      outcome: result['outcome'] as String? ?? 'case',
      message: result['message'] as String? ?? '',
      amountMinor: (result['amount_minor'] as num?)?.toInt(),
      points: (result['points'] as num?)?.toInt(),
      respondBy: DateTime.tryParse(result['respond_by'] as String? ?? '')?.toLocal(),
    );
  }

  final String disputeId;
  final String outcome;
  final String message;
  final int? amountMinor;
  final int? points;
  final DateTime? respondBy;

  bool get settled => outcome == 'points' || outcome == 'refund';
}

/// One line chosen in the item picker, and how many of it.
@immutable
class ProblemItem {
  const ProblemItem({required this.lineId, required this.quantity});

  final String lineId;
  final int quantity;
}
