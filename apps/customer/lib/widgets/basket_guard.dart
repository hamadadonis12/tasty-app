import 'package:flutter/material.dart';

import '../l10n/tr.dart';
import '../models/restaurant.dart';
import '../state/cart_controller.dart';

/// One restaurant per basket (audit CA-08).
///
/// Binds the basket to [restaurant] when it is empty or already from there.
/// When it holds something from another restaurant, asks the customer whether
/// to start a new basket instead of mixing the two: one order comes from one
/// kitchen. True when something from [restaurant] may now be added.
///
/// Used by every "add to basket" button, so a dish and a meal deal follow the
/// same rule.
Future<bool> bindBasketTo(BuildContext context, Restaurant restaurant, {CartController? cart}) async {
  final basket = cart ?? CartController.instance;

  bool bind() => basket.setRestaurant(
        id: restaurant.id,
        name: restaurant.name,
        branchId: restaurant.branchId,
        assetKey: restaurant.assetKey,
        branchName: restaurant.branchName,
      );

  if (bind()) return true;

  final replace = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Start a new bag?')),
      content: Text(tr('Your bag has items from {restaurant}. One order comes from one restaurant.', {
        'restaurant': basket.restaurantName ?? tr('another restaurant'),
      })),
      actions: [
        TextButton(
          key: const Key('keep-basket'),
          onPressed: () => Navigator.pop(ctx, false),
          child: Text(tr('Keep my bag')),
        ),
        FilledButton(
          key: const Key('replace-basket'),
          onPressed: () => Navigator.pop(ctx, true),
          child: Text(tr('Start a new bag')),
        ),
      ],
    ),
  );
  if (replace != true) return false;

  basket.clear();
  return bind();
}
