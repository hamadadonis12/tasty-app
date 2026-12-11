import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../screens/customer/cart_screen.dart';
import '../../screens/customer/restaurant_detail_screen.dart';
import '../../state/cart_controller.dart';
import '../../widgets/basket_guard.dart';
import '../session/customer_services.dart';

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

  return ReorderOutcome(added: added, missing: missing);
}

/// "Reorder" (TL-060): the same dishes and options go back in the bag, from
/// today's menu, and the bag opens. What cannot be had now is said, by name.
/// It used to open the restaurant with an empty bag. The one way to reorder,
/// from Home, Orders and the receipt alike (plan RO1, RO2).
Future<void> reorderOrder(BuildContext context, CustomerOrder order) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final navigator = Navigator.of(context);
  final catalogue = CustomerServices.instance.catalogue;
  final branchId = order.branchId;
  final name = order.restaurant ?? tr('This restaurant');

  void say(String message) => messenger?.showSnackBar(SnackBar(content: Text(message)));

  // The same kitchen, if it can reach the customer now. Saying so beats
  // opening some other restaurant.
  if (branchId == null || catalogue.byBranchId(branchId) == null) {
    say(tr('{restaurant} is not delivering to you right now.', {'restaurant': name}));
    return;
  }

  final receipt = order.items.isEmpty ? await CustomerServices.instance.orders.receipt(order.id) : order;
  final restaurant = await catalogue.loadMenu(branchId);
  if (!context.mounted) return;
  if (receipt == null || restaurant == null) {
    say(tr('Something went wrong. Please try again.'));
    return;
  }
  if (!restaurant.canOrder) {
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }
  if (!await bindBasketTo(context, restaurant)) return;
  if (!context.mounted) return;

  final outcome = reorderInto(CartController.instance, receipt, restaurant);
  if (outcome.added == 0) {
    say(tr('None of these dishes can be ordered right now.'));
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }
  if (outcome.missing.isNotEmpty) {
    say(tr('Added to your bag. Not available now: {items}.', {'items': outcome.missing.join(', ')}));
  }
  navigator.push(MaterialPageRoute(builder: (_) => const CartScreen()));
}
