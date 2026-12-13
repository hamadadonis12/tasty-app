import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../screens/customer/cart_screen.dart';
import '../../screens/customer/restaurant_detail_screen.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../services/analytics.dart';
import '../../widgets/basket_guard.dart';
import '../../widgets/change_notes.dart';
import '../session/customer_services.dart';

/// Whether a past order offers "Order again" (plan RO2; staging QA R13).
///
/// A delivered order, and a cancelled one: the customer still wants that
/// food, and the testers' only past orders were cancelled, so they never saw
/// the button. The bag is filled from today's menu and says which dishes are
/// gone. Home's "Order again" row stays delivered-only: it is a claim about
/// what this person ate (TL-060).
bool canOrderAgain(CustomerOrder order) =>
    (order.status == 'delivered' || order.status == 'cancelled') && order.items.isNotEmpty;

/// What "Reorder" managed to put back in the bag (TL-060).
@immutable
class ReorderOutcome {
  const ReorderOutcome({required this.added, required this.missing, this.notes = const []});

  /// How many dishes went in.
  final int added;

  /// The dishes (by name) that could not: sold out, off the menu, or an
  /// option that no longer exists.
  final List<String> missing;

  /// What changed since that order, in plain words (plan RO1): each dish
  /// that could not go back, and each price that moved.
  final List<ChangeNote> notes;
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
  final notes = <ChangeNote>[];

  void gone(String name) {
    missing.add(name);
    notes.add(ChangeNote.notAdded(name));
  }

  // A price the customer paid then, against today's (plan RO1). Receipts
  // from before unit prices were sent say 0: nothing to compare.
  void compare(String name, double today, int thenCentimes) {
    final now = (today * 100).round();
    if (thenCentimes <= 0 || now == thenCentimes) return;
    notes.add(ChangeNote.price(name, formatFc(now ~/ 100), formatFc(thenCentimes ~/ 100)));
  }

  for (final line in order.items) {
    final comboId = line.comboId;
    if (comboId != null) {
      final combo = restaurant.combos.where((c) => c.id == comboId).firstOrNull;
      if (combo == null) {
        gone(line.name);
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
      compare(combo.name, combo.priceCentimes / 100, line.unitPriceCentimes);
      added += line.quantity;
      continue;
    }

    final item = restaurant.menu.where((m) => m.id == line.itemId).firstOrNull;
    if (item == null || !item.available) {
      gone(line.name);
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
      gone(line.name);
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
    compare(item.name, price, line.unitPriceCentimes);
    added += line.quantity;
  }

  // Counted once, for the real bag: reorderOrder also tries a spare one.
  if (identical(cart, CartController.instance)) {
    Analytics.instance.track(AnalyticsEvent.reorder, {'order_id': order.id, 'items': added, 'missing': missing.length});
  }
  return ReorderOutcome(added: added, missing: missing, notes: notes);
}

/// "Reorder" (TL-060, plan RO1): the same dishes and options go back in the
/// bag, from today's menu, and the bag opens with what changed said at the
/// top ("Fries is not available now, so it was not added", "Burger is now
/// 9 500 FC (was 8 500 FC)"); the bag itself then checks the lot with the
/// restaurant. A bag holding another restaurant's dishes is asked about
/// first. When nothing can be ordered, it says so and opens the restaurant.
/// The one way to reorder, from Home, Orders and the receipt alike (plan
/// RO1, RO2).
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
    // Closed or paused: its page says when, and offers a time for later.
    say(tr('{restaurant} is not taking orders right now.', {'restaurant': restaurant.name}));
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }

  // Nothing orderable is said before the bag is touched: a bag from another
  // restaurant is not emptied for nothing.
  final trial = CartController.detached();
  trial.setRestaurant(id: restaurant.id, name: restaurant.name, branchId: restaurant.branchId, branchName: restaurant.branchName);
  if (reorderInto(trial, receipt, restaurant).added == 0) {
    say(tr('None of these dishes can be ordered right now.'));
    navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
    return;
  }

  // Another restaurant's dishes in the bag: asked first.
  if (!await bindBasketTo(context, restaurant)) return;
  if (!context.mounted) return;

  final outcome = reorderInto(CartController.instance, receipt, restaurant);
  navigator.push(MaterialPageRoute(
    builder: (_) => CartScreen(
      notes: outcome.notes,
      notesTitle: outcome.notes.isEmpty ? null : tr('Your order is back in your bag'),
    ),
  ));
}
