import 'package:flutter/foundation.dart';

/// A meal deal near the customer, for the Offer zone (`GET
/// /customer/meal-deals`): a combo that costs less than its dishes bought
/// one by one, at the branch named.
@immutable
class MealDeal {
  const MealDeal({
    required this.id,
    required this.name,
    required this.branchId,
    required this.priceCentimes,
    required this.savingCentimes,
    this.separatePriceCentimes = 0,
    this.currency = 'CDF',
    this.restaurantName = '',
    this.branchName,
    this.items = const [],
  });

  /// Null without an id or a branch.
  static MealDeal? fromJson(Object? raw) {
    if (raw is! Map) return null;
    final json = raw.cast<String, dynamic>();
    final id = json['id'];
    final branch = (json['branch'] as Map?)?['id'];
    if (id is! String || id.isEmpty || branch is! String || branch.isEmpty) return null;
    return MealDeal(
      id: id,
      name: json['name'] as String? ?? '',
      branchId: branch,
      branchName: (json['branch'] as Map?)?['name'] as String?,
      restaurantName: (json['restaurant'] as Map?)?['name'] as String? ?? '',
      priceCentimes: (json['price_centimes'] as num?)?.toInt() ?? 0,
      separatePriceCentimes: (json['separate_price_centimes'] as num?)?.toInt() ?? 0,
      savingCentimes: (json['saving_centimes'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      items: [
        for (final row in ((json['items'] as List?) ?? const []).whereType<Map>())
          if (row['name'] is String) row['name'] as String,
      ],
    );
  }

  final String id;
  final String name;
  final String branchId;
  final String? branchName;
  final String restaurantName;
  final int priceCentimes;
  final int separatePriceCentimes;
  final int savingCentimes;
  final String currency;

  /// The dishes in it, by name.
  final List<String> items;
}
