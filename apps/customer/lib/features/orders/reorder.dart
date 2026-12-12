import 'package:flutter/foundation.dart';

import '../../domain/models/order_models.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/cart_controller.dart';
import '../../services/analytics.dart';

/// What "Reorder" managed to put back in the bag (TL-060).
@immutable
class ReorderOutcome {
  const ReorderOutcome({required this.added, required this.missing});

  /// How many dishes went in.
  final int added;

  /// The dishes (by name) that could not: sold out, off the menu, or an
  /// option that no longer exists.
  final List<String> missing;
}

/// The lines of a past order, as bag lines from today's menu (TL-060).
///
/// Each dish is looked up on [restaurant]'s current menu by the id the
/// receipt carries, with its options; the price is today's. A dish that is
/// gone, sold out, or whose option no longer exists is reported, not
/// guessed at. "Reorder" used to open the restaurant with an empty bag.
ReorderOutcome reorderInto(CartController cart, CustomerOrder order, Restaurant restaurant) {
  var added = 0;
  final missing = <String>[];

  for (final line in order.items) {
    final comboId = line.comboId;
    if (comboId != null) {
      final combo = restaurant.combos.where((c) => c.id == comboId).firstOrNull;
      if (combo == null) {
        missing.add(line.name);
        continue;
      }
      cart.add(CartItem(
        id: 'combo:${combo.id}',
        comboId: combo.id,
        name: combo.name,
        price: combo.priceCentimes / 100,
        image: restaurant.heroImage,
        assetKey: restaurant.assetKey,
        modifier: combo.items.isEmpty ? null : combo.items.join(' + '),
        quantity: line.quantity,
      ));
      added += line.quantity;
      continue;
    }

    final item = restaurant.menu.where((m) => m.id == line.itemId).firstOrNull;
    if (item == null || !item.available) {
      missing.add(line.name);
      continue;
    }

    // Every option chosen then must still be on the dish.
    final wanted = [for (final m in line.modifiers) m.id];
    final options = <(ModifierGroup, ModifierOption)>[
      for (final g in item.modifiers)
        for (final o in g.options)
          if (o.id != null && wanted.contains(o.id)) (g, o),
    ];
    if (wanted.any((id) => id == null) || options.length != wanted.length) {
      missing.add(line.name);
      continue;
    }

    var price = item.price;
    for (final (_, o) in options) {
      price += o.priceDelta;
    }
    cart.add(CartItem(
      id: item.id,
      menuItemId: item.id,
      modifierIds: [for (final (_, o) in options) o.id!],
      assetKey: item.assetKey,
      name: item.name,
      price: price,
      image: item.image,
      modifier: options.isEmpty ? null : options.map((p) => p.$2.name).join(', '),
      quantity: line.quantity,
    ));
    added += line.quantity;
  }

  Analytics.instance.track(AnalyticsEvent.reorder, {'order_id': order.id, 'items': added, 'missing': missing.length});
  return ReorderOutcome(added: added, missing: missing);
}
