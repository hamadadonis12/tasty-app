import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/browse_models.dart';
import '../../l10n/tr.dart';
import '../../models/menu_item.dart';
import '../../screens/customer/cart_screen.dart';
import '../../screens/customer/customize_order_screen.dart';
import '../../screens/customer/restaurant_detail_screen.dart';
import '../../state/cart_controller.dart';
import '../../widgets/basket_guard.dart';
import '../session/customer_services.dart';

/// The bag line for [item] with these options, from the menu as it is now:
/// today's names and prices, and only options still on the dish.
CartItem cartLineFor(MenuItem item, {List<String> modifierIds = const [], int quantity = 1}) {
  var price = item.price;
  final names = <String>[];
  final ids = <String>[];
  for (final group in item.modifiers) {
    for (final option in group.options) {
      final id = option.id;
      if (id != null && modifierIds.contains(id)) {
        price += option.priceDelta;
        names.add(option.name);
        ids.add(id);
      }
    }
  }
  return CartItem(
    id: item.id,
    menuItemId: item.id,
    modifierIds: ids,
    assetKey: item.assetKey,
    name: item.name,
    price: price,
    image: item.image,
    modifier: names.isEmpty ? null : names.join(', '),
    quantity: quantity,
  );
}

/// Whether these option ids are a complete, valid choice for [item] today:
/// every id still on the dish, every group's minimum met and none over its
/// limit.
bool choicesStillValid(MenuItem item, List<String> modifierIds) {
  final known = {
    for (final g in item.modifiers)
      for (final o in g.options)
        if (o.id != null) o.id!,
  };
  if (!modifierIds.every(known.contains)) return false;
  for (final g in item.modifiers) {
    final chosen = g.options.where((o) => o.id != null && modifierIds.contains(o.id)).length;
    if (chosen < choicesNeeded(g)) return false;
    if (!g.multiSelect && chosen > 1) return false;
    if (g.maxSelect != null && chosen > g.maxSelect!) return false;
  }
  return true;
}

/// "Your usual" (personal Home): the same dish with the same options back in
/// the bag in one tap, at today's price.
///
/// When it cannot be had the same way - the restaurant no longer reaches the
/// customer, the dish is sold out, an option is gone - it says so in plain
/// words and opens what can still be chosen, rather than guessing.
Future<void> addUsualDish(BuildContext context, UsualDish dish) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final navigator = Navigator.of(context);
  final catalogue = CustomerServices.instance.catalogue;
  final name = dish.restaurant ?? tr('This restaurant');

  void say(String message, {SnackBarAction? action}) => messenger
    ?..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(message), action: action, behavior: SnackBarBehavior.floating));

  if (catalogue.byBranchId(dish.branchId) == null) {
    say(tr('{restaurant} is not delivering to you right now.', {'restaurant': name}));
    return;
  }

  final restaurant = await catalogue.loadMenu(dish.branchId);
  if (!context.mounted) return;
  if (restaurant == null || restaurant.menu.isEmpty) {
    say(tr('Something went wrong. Please try again.'));
    return;
  }
  if (!restaurant.canOrder) {
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }

  final item = restaurant.menu.where((m) => m.id == dish.itemId).firstOrNull;
  if (item == null || !item.available) {
    say(tr('{dish} is not available right now.', {'dish': dish.name}));
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }

  if (!choicesStillValid(item, dish.modifierIds)) {
    // The options changed since: the customer chooses again.
    await showOptionsSheet(context, item: item, restaurant: restaurant, preselected: dish.modifierIds);
    return;
  }

  if (!await bindBasketTo(context, restaurant)) return;
  if (!context.mounted) return;
  HapticFeedback.lightImpact();
  CartController.instance.add(cartLineFor(item, modifierIds: dish.modifierIds, quantity: dish.quantity));
  say(
    tr('{dish} is in your bag', {'dish': item.name}),
    action: SnackBarAction(
      label: tr('View bag'),
      onPressed: () => navigator.push(MaterialPageRoute(builder: (_) => const CartScreen())),
    ),
  );
}
