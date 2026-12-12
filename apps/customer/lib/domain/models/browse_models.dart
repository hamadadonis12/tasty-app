import 'package:flutter/foundation.dart';

/// An offer's kind in this app's words: the API says 'percent_off' and
/// 'amount_off' (plan F4); close-out said 'percent' and 'fixed'. Other kinds
/// ('free_delivery', 'buy_x_get_y') pass through, and anything that is not a
/// string is ''.
String offerKind(Object? raw) => switch (raw) {
      'percent' || 'percent_off' => 'percent',
      'fixed' || 'amount_off' => 'fixed',
      final String other => other,
      _ => '',
    };

/// An advertised discount code a restaurant row, the menu and the Offers
/// screen show (customer app "Deals", HungerStation plan F4; `offers[]` on
/// `GET /customer/restaurants` and on the menu's restaurant).
///
/// Only codes an administrator chose to show everybody reach the app. The
/// code still has to be typed at checkout, where the server applies every
/// rule again (one use each, first order only, minimum basket). The server
/// also words a short [label] ("20% off") and its [conditions]; when an
/// older API sends only the figures, the app words them itself
/// (restaurant_facts.dart).
@immutable
class StorefrontOffer {
  const StorefrontOffer({
    required this.id,
    required this.code,
    required this.kind,
    this.percentBps = 0,
    this.amountMinor = 0,
    this.currency = 'CDF',
    this.minSubtotalMinor = 0,
    this.maxDiscountMinor,
    this.firstOrderOnly = false,
    this.endsAt,
    this.savingBps = 0,
    this.label,
    this.conditions = const [],
  });

  /// Null for an entry with neither a code nor a label: nothing to show.
  static StorefrontOffer? fromJson(Map<String, dynamic> json) {
    final rawCode = json['code'];
    final code = rawCode is String ? rawCode.trim() : '';
    final rawLabel = json['label'];
    final label = rawLabel is String && rawLabel.trim().isNotEmpty ? rawLabel.trim() : null;
    if (code.isEmpty && label == null) return null;
    return StorefrontOffer(
      id: json['id'] as String? ?? code,
      code: code,
      kind: offerKind(json['kind']) == 'fixed' ? 'fixed' : 'percent',
      percentBps: (json['percent_bps'] as num?)?.toInt() ?? 0,
      amountMinor: (json['amount_minor'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      minSubtotalMinor: (json['min_subtotal_minor'] as num?)?.toInt() ?? 0,
      maxDiscountMinor: (json['max_discount_minor'] as num?)?.toInt(),
      firstOrderOnly: json['first_order_only'] == true,
      endsAt: DateTime.tryParse(json['ends_at'] as String? ?? '')?.toLocal(),
      savingBps: (json['saving_bps'] as num?)?.toInt() ?? 0,
      label: label,
      conditions: ((json['conditions'] as List?) ?? const [])
          .whereType<String>()
          .map((c) => c.trim())
          .where((c) => c.isNotEmpty)
          .toList(growable: false),
    );
  }

  /// The offers in [raw], or null when it is not a list (an API that sends
  /// none).
  static List<StorefrontOffer>? listFrom(Object? raw) {
    if (raw is! List) return null;
    return raw
        .whereType<Map>()
        .map((e) => StorefrontOffer.fromJson(e.cast<String, dynamic>()))
        .whereType<StorefrontOffer>()
        .toList(growable: false);
  }

  final String id;

  /// What the customer types at checkout ("NOEL15"); empty when an older
  /// API sent only the worded label.
  final String code;

  /// The server's short wording for the row ("20% off"), in the customer's
  /// language, or null when it sent none.
  final String? label;

  /// The server's sentences behind it: the code to type, the minimum, the
  /// end... Empty when it sent none.
  final List<String> conditions;

  /// 'percent' or 'fixed'.
  final String kind;

  /// 1500 is 15%.
  final int percentBps;

  /// For a fixed amount off, in [currency]'s minor unit.
  final int amountMinor;
  final String currency;

  /// The smallest food total it applies to, in [currency]'s minor unit.
  final int minSubtotalMinor;

  /// The most it takes off, when it has a ceiling.
  final int? maxDiscountMinor;

  final bool firstOrderOnly;
  final DateTime? endsAt;

  /// Its saving on a typical bag, in hundredths of a percent: what the
  /// server ranks offers by.
  final int savingBps;

  bool get isPercent => offerKind(kind) == 'percent';

  /// "15" for 15%, "12.5" for 12.5%.
  String get percentText {
    final whole = percentBps ~/ 100;
    final rest = percentBps % 100;
    if (rest == 0) return '$whole';
    return (percentBps / 100).toStringAsFixed(rest % 10 == 0 ? 1 : 2);
  }
}

/// An offer a restaurant runs itself (restaurant portal, "Offers"; close-out):
/// "20% off the whole menu", "Free delivery", "Buy 2, get 1 free". From
/// `GET /customer/deals` and the `offers` of a branch's menu.
///
/// Unlike [StorefrontOffer] there is no code: checkout applies it by itself
/// when the bag meets its conditions.
@immutable
class RestaurantDeal {
  const RestaurantDeal({
    required this.id,
    required this.kind,
    required this.branchId,
    required this.headline,
    this.restaurantId,
    this.conditions = const [],
    this.endsAt,
    this.percentBps = 0,
    this.amountMinor = 0,
    this.currency = 'CDF',
    this.buyQuantity,
    this.getQuantity,
  });

  /// Null without an id or a branch.
  static RestaurantDeal? fromJson(Map<String, dynamic> json) {
    final id = json['id'];
    final branch = (json['branch'] as Map?)?['id'];
    if (id is! String || id.isEmpty || branch is! String || branch.isEmpty) return null;
    return RestaurantDeal(
      id: id,
      kind: offerKind(json['kind']),
      branchId: branch,
      restaurantId: (json['restaurant'] as Map?)?['id'] as String?,
      // The merged API words every offer as `label`; `headline` was
      // close-out's name for it.
      headline: json['headline'] as String? ?? json['label'] as String? ?? '',
      conditions: ((json['conditions'] as List?) ?? const []).whereType<String>().toList(growable: false),
      endsAt: DateTime.tryParse(json['ends_at'] as String? ?? '')?.toLocal(),
      percentBps: (json['percent_bps'] as num?)?.toInt() ?? 0,
      amountMinor: (json['amount_minor'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      buyQuantity: (json['buy_quantity'] as num?)?.toInt(),
      getQuantity: (json['get_quantity'] as num?)?.toInt(),
    );
  }

  /// The deals in a list from the server, skipping any that cannot be used.
  static List<RestaurantDeal> listFrom(Object? json) => [
        for (final row in (json is List ? json : const []).whereType<Map>())
          ?RestaurantDeal.fromJson(row.cast<String, dynamic>()),
      ];

  final String id;

  /// 'percent', 'fixed', 'free_delivery' or 'buy_x_get_y'.
  final String kind;

  /// The branch it is on at; the restaurant page of that branch shows it.
  final String branchId;
  final String? restaurantId;

  /// The server's own words, in the app's language ("20% off the whole menu").
  final String headline;

  /// Its conditions, one per line, in the app's language.
  final List<String> conditions;
  final DateTime? endsAt;

  /// 2000 is 20%.
  final int percentBps;

  /// For a fixed amount off, in [currency]'s minor unit.
  final int amountMinor;
  final String currency;

  final int? buyQuantity;
  final int? getQuantity;

  bool get isFreeDelivery => kind == 'free_delivery';

  /// "20" for 20%, "12.5" for 12.5%.
  String get percentText {
    final rest = percentBps % 100;
    if (rest == 0) return '${percentBps ~/ 100}';
    return (percentBps / 100).toStringAsFixed(rest % 10 == 0 ? 1 : 2);
  }

  /// Its saving as a share of the bag, in hundredths of a percent, for
  /// ranking the Offers list next to advertised codes: a percent off counts
  /// as itself, anything else as nothing.
  int get savingBps => kind == 'percent' ? percentBps : 0;
}

/// One dish of "Your usual" on Home (`GET /customer/orders/usual`): a dish
/// this customer had delivered again and again, with the ids to put it back
/// in the bag.
@immutable
class UsualDish {
  const UsualDish({
    required this.itemId,
    required this.name,
    required this.branchId,
    this.restaurantId,
    this.restaurant,
    this.modifierIds = const [],
    this.modifierNames = const [],
    this.quantity = 1,
    this.timesOrdered = 0,
    this.lastOrderedAt,
    this.unitPriceCentimes = 0,
    this.currency = 'CDF',
  });

  /// Null without the ids a bag needs.
  static UsualDish? fromJson(Map<String, dynamic> json) {
    final itemId = json['item_id'];
    final branchId = json['branch_id'];
    if (itemId is! String || itemId.isEmpty || branchId is! String || branchId.isEmpty) return null;
    final modifiers = ((json['modifiers'] as List?) ?? const []).whereType<Map>().toList();
    return UsualDish(
      itemId: itemId,
      name: json['name'] as String? ?? '',
      branchId: branchId,
      restaurantId: json['restaurant_id'] as String?,
      restaurant: json['restaurant'] as String?,
      modifierIds: [for (final m in modifiers) if (m['id'] is String) m['id'] as String],
      modifierNames: [for (final m in modifiers) if (m['name'] is String) m['name'] as String],
      quantity: (json['quantity'] as num?)?.toInt() ?? 1,
      timesOrdered: (json['times_ordered'] as num?)?.toInt() ?? 0,
      lastOrderedAt: DateTime.tryParse(json['last_ordered_at'] as String? ?? '')?.toLocal(),
      unitPriceCentimes: (json['unit_price_centimes'] as num?)?.toInt() ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
    );
  }

  final String itemId;
  final String name;
  final String branchId;
  final String? restaurantId;
  final String? restaurant;

  /// The options chosen, by id; [modifierNames] are for the card only.
  final List<String> modifierIds;
  final List<String> modifierNames;

  /// How many the customer took last time.
  final int quantity;
  final int timesOrdered;
  final DateTime? lastOrderedAt;

  /// What it cost then: shown on the card, never charged.
  final int unitPriceCentimes;
  final String currency;
}
