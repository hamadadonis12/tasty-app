import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../domain/models/catalogue_models.dart';
import '../features/catalogue/branch_state_label.dart';
import '../l10n/tr.dart';
import '../models/menu_item.dart';
import '../models/restaurant.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';
import 'basket_guard.dart';
import 'dish_marks.dart';
import 'tasty_food_image.dart';

/// What a customer needs to know about a dish beyond its name and price
/// (audit G-125): when it is served, its allergens and dietary marks, and the
/// restaurant's extra photos. The words come from the backend, already in the
/// customer's language.
class DishDetails extends StatelessWidget {
  const DishDetails({super.key, required this.item});

  final MenuItem item;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final note = item.servingNote;

    if (note == null && item.allergens.isEmpty && item.dietary.isEmpty && item.gallery.isEmpty) {
      return const SizedBox.shrink();
    }

    return Column(
      key: const Key('dish-details'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        // First, before anything else: it contains what the customer said
        // they avoid (QA Q1, food safety).
        DishAllergyWarning(item: item),
        if (note != null) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Row(
            children: [
              Icon(Icons.schedule, size: 16, color: scheme.onSurfaceVariant),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  tr('Served {times}', {'times': note}),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ),
            ],
          ),
        ],
        if (item.dietary.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final mark in item.dietary)
                Chip(
                  label: Text(mark),
                  visualDensity: VisualDensity.compact,
                  backgroundColor: scheme.secondaryContainer,
                ),
            ],
          ),
        ],
        if (item.allergens.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Text(tr('Contains'), style: text.labelMedium),
          const SizedBox(height: 4),
          Text(
            item.allergens.join(', '),
            key: const Key('dish-allergens'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
        if (item.gallery.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          SizedBox(
            height: 84,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              itemCount: item.gallery.length,
              separatorBuilder: (_, _) => const SizedBox(width: 8),
              itemBuilder: (context, index) => TastyFoodImage(
                path: item.gallery[index],
                width: 84,
                height: 84,
                borderRadius: TastyRadii.cardRadius,
                semanticLabel: tr('Photo of {dish}', {'dish': item.name}),
              ),
            ),
          ),
        ],
      ],
    );
  }
}

/// The restaurant's meal deals, each at its one price (audit G-125).
///
/// Each one goes in the basket as a single line at its bundle price; the order
/// carries the combo's id and the server works out the dishes in it. Adding
/// one follows the same one-restaurant rule as a dish does.
class CombosSection extends StatelessWidget {
  const CombosSection({super.key, required this.combos, this.currency = 'CDF', this.restaurant});

  final List<ComboDto> combos;
  final String currency;

  /// Where the combos come from. Without one (a storefront that did not come
  /// from the backend) the deals are shown but cannot be added.
  final Restaurant? restaurant;

  /// Why nothing can be added right now, or null when it can.
  String? get _blockedReason {
    final r = restaurant;
    if (r == null || r.branchId == null) return tr('Not available to order');
    // The same words as the restaurant page (customer app audit P0 item 1);
    // busy still takes orders.
    if (!r.canOrder) return BranchStateText.short(r.status) ?? tr('Closed now');
    return null;
  }

  Future<void> _add(BuildContext context, ComboDto combo) async {
    final r = restaurant;
    if (r == null) return;

    final messenger = ScaffoldMessenger.maybeOf(context);
    if (!await bindBasketTo(context, r)) return;

    CartController.instance.add(
      CartItem(
        id: 'combo:${combo.id}',
        comboId: combo.id,
        name: combo.name,
        // What the customer was shown. The server prices it again at checkout.
        price: combo.priceCentimes / 100,
        image: r.heroImage,
        assetKey: r.assetKey,
        modifier: combo.items.isEmpty ? null : combo.items.join(' + '),
      ),
    );

    messenger?.showSnackBar(
      SnackBar(content: Text(tr('{item} added to your bag', {'item': combo.name}))),
    );
  }

  /// A dish's price on this restaurant's menu, in centimes.
  int? _priceOf(String itemId) {
    for (final item in restaurant?.menu ?? const <MenuItem>[]) {
      if (item.id == itemId) return item.priceCentimes ?? (item.price * 100).round();
    }
    return null;
  }

  /// "Save 6 000 FC" over the separate price struck through, when the deal
  /// is cheaper; "Separately 54 000 FC" when it is not, so the customer can
  /// compare (a combo once cost 90 000 FC for 54 000 FC of food). Nothing
  /// when the separate price cannot be known.
  List<Widget> _comparison(ComboDto combo, ColorScheme scheme, TextTheme text) {
    final separate = combo.separateTotal(_priceOf);
    if (separate == null) return const [];
    final saving = separate - combo.priceCentimes;
    if (saving > 0) {
      return [
        Text(
          formatMoney(separate, currency),
          key: Key('combo-separate-${combo.id}'),
          style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant, decoration: TextDecoration.lineThrough),
        ),
        Text(
          tr('Save {amount}', {'amount': formatMoney(saving, currency)}),
          key: Key('combo-saving-${combo.id}'),
          style: text.labelSmall?.copyWith(color: scheme.onSurface, fontWeight: FontWeight.w700),
        ),
      ];
    }
    return [
      Text(
        tr('Separately {amount}', {'amount': formatMoney(separate, currency)}),
        key: Key('combo-separate-${combo.id}'),
        style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
      ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    if (combos.isEmpty) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final blocked = _blockedReason;

    return Column(
      key: const Key('combos-section'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(tr('Meal deals'), style: text.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        for (final combo in combos)
          Container(
            margin: const EdgeInsets.only(bottom: TastySpacing.stackSm),
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.cardRadius,
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(combo.name, style: text.titleSmall),
                      const SizedBox(height: 2),
                      Text(
                        combo.items.join(' + '),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 12),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    Text(formatMoney(combo.priceCentimes, currency), style: text.titleSmall),
                    // Against the dishes bought one by one (staging QA S4).
                    ..._comparison(combo, scheme, text),
                    const SizedBox(height: 4),
                    if (blocked == null)
                      FilledButton.tonalIcon(
                        key: Key('add-combo-${combo.id}'),
                        onPressed: () => _add(context, combo),
                        icon: const Icon(Icons.add, size: 18),
                        label: Text(tr('Add')),
                      )
                    else
                      Text(blocked, style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant)),
                  ],
                ),
              ],
            ),
          ),
      ],
    );
  }
}
